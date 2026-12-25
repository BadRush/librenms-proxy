package storage

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"os"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
	_ "modernc.org/sqlite"
)

// Batch represents a single signed chronological telemetry unit queued in SQLite WAL.
type Batch struct {
	Seq           uint64
	CollectedAt   int64
	PrevHash      string
	ChainHash     string
	PayloadSHA256 string
	Signature     string
	PayloadRaw    string
}

// Queue provides a crash-safe SQLite WAL FIFO ring buffer for store-and-forward polling.
type Queue struct {
	db            *sql.DB
	dbPath        string
	proxyUUID     string
	signingSecret string
	retentionDays int
	maxDiskBytes  int64
}

// Open initializes the SQLite WAL database and schema.
func Open(dbPath, proxyUUID, signingSecret string, retentionDays int, maxDiskMB int) (*Queue, error) {
	if retentionDays <= 0 {
		retentionDays = 14
	}
	if maxDiskMB <= 0 {
		maxDiskMB = 2048
	}

	dsn := fmt.Sprintf("file:%s?_pragma=journal_mode(WAL)&_pragma=synchronous(FULL)&_pragma=busy_timeout(5000)&_pragma=auto_vacuum(INCREMENTAL)", dbPath)
	db, err := sql.Open("sqlite", dsn)
	if err != nil {
		return nil, fmt.Errorf("open sqlite queue: %w", err)
	}
	db.SetMaxOpenConns(1)

	q := &Queue{
		db:            db,
		dbPath:        dbPath,
		proxyUUID:     proxyUUID,
		signingSecret: signingSecret,
		retentionDays: retentionDays,
		maxDiskBytes:  int64(maxDiskMB) * 1024 * 1024,
	}

	if err := q.migrate(); err != nil {
		_ = db.Close()
		return nil, err
	}

	return q, nil
}

func (q *Queue) migrate() error {
	const schema = `
	CREATE TABLE IF NOT EXISTS proxy_state (
		id INTEGER PRIMARY KEY CHECK (id = 1),
		last_seq INTEGER NOT NULL DEFAULT 0,
		last_chain_hash TEXT NOT NULL,
		manifest_version INTEGER NOT NULL DEFAULT 0,
		manifest_json TEXT NOT NULL DEFAULT ''
	);

	CREATE TABLE IF NOT EXISTS queued_batches (
		seq INTEGER PRIMARY KEY,
		collected_at INTEGER NOT NULL,
		prev_hash TEXT NOT NULL,
		chain_hash TEXT NOT NULL,
		payload_sha256 TEXT NOT NULL,
		signature TEXT NOT NULL,
		payload_raw TEXT NOT NULL,
		created_at INTEGER NOT NULL
	);

	CREATE INDEX IF NOT EXISTS idx_queued_batches_collected ON queued_batches(collected_at);
	`
	if _, err := q.db.Exec(schema); err != nil {
		return fmt.Errorf("migrate sqlite schema: %w", err)
	}

	_, err := q.db.Exec(
		`INSERT OR IGNORE INTO proxy_state (id, last_seq, last_chain_hash) VALUES (1, 0, ?)`,
		crypto.GenesisHash,
	)
	if err != nil {
		return fmt.Errorf("init proxy_state: %w", err)
	}
	return nil
}

// Close closes the underlying SQLite database cleanly.
func (q *Queue) Close() error {
	return q.db.Close()
}

// Enqueue signs and appends a new telemetry batch atomically to the FIFO tail.
func (q *Queue) Enqueue(ctx context.Context, collectedAt int64, rawPayload []byte) (*Batch, error) {
	tx, err := q.db.BeginTx(ctx, nil)
	if err != nil {
		return nil, fmt.Errorf("begin enqueue tx: %w", err)
	}
	defer func() { _ = tx.Rollback() }()

	var lastSeq uint64
	var prevHash string
	if err := tx.QueryRowContext(ctx, `SELECT last_seq, last_chain_hash FROM proxy_state WHERE id = 1`).Scan(&lastSeq, &prevHash); err != nil {
		return nil, fmt.Errorf("read proxy_state: %w", err)
	}

	nextSeq := lastSeq + 1
	payloadHash := crypto.ComputePayloadHash(rawPayload)
	chainHash := crypto.ComputeChainHash(q.proxyUUID, nextSeq, collectedAt, prevHash, payloadHash)
	signature := crypto.SignatureHeader(q.signingSecret, chainHash)

	_, err = tx.ExecContext(ctx, `
		INSERT INTO queued_batches (seq, collected_at, prev_hash, chain_hash, payload_sha256, signature, payload_raw, created_at)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?)
	`, nextSeq, collectedAt, prevHash, chainHash, payloadHash, signature, string(rawPayload), time.Now().Unix())
	if err != nil {
		return nil, fmt.Errorf("insert queued batch: %w", err)
	}

	_, err = tx.ExecContext(ctx, `UPDATE proxy_state SET last_seq = ?, last_chain_hash = ? WHERE id = 1`, nextSeq, chainHash)
	if err != nil {
		return nil, fmt.Errorf("update proxy_state: %w", err)
	}

	if err := tx.Commit(); err != nil {
		return nil, fmt.Errorf("commit enqueue tx: %w", err)
	}

	_ = q.enforceRetention(ctx)

	return &Batch{
		Seq:           nextSeq,
		CollectedAt:   collectedAt,
		PrevHash:      prevHash,
		ChainHash:     chainHash,
		PayloadSHA256: payloadHash,
		Signature:     signature,
		PayloadRaw:    string(rawPayload),
	}, nil
}

// PeekFIFO returns up to limit oldest queued batches in strict ascending seq order.
func (q *Queue) PeekFIFO(ctx context.Context, limit int) ([]Batch, error) {
	if limit <= 0 {
		limit = 20
	}
	rows, err := q.db.QueryContext(ctx, `
		SELECT seq, collected_at, prev_hash, chain_hash, payload_sha256, signature, payload_raw
		FROM queued_batches
		ORDER BY seq ASC
		LIMIT ?
	`, limit)
	if err != nil {
		return nil, fmt.Errorf("query queued_batches: %w", err)
	}
	defer rows.Close()

	var batches []Batch
	for rows.Next() {
		var b Batch
		if err := rows.Scan(&b.Seq, &b.CollectedAt, &b.PrevHash, &b.ChainHash, &b.PayloadSHA256, &b.Signature, &b.PayloadRaw); err != nil {
			return nil, fmt.Errorf("scan queued batch: %w", err)
		}
		batches = append(batches, b)
	}
	return batches, rows.Err()
}

// Ack deletes all queued batches up to and including ackedSeq.
func (q *Queue) Ack(ctx context.Context, ackedSeq uint64) error {
	_, err := q.db.ExecContext(ctx, `DELETE FROM queued_batches WHERE seq <= ?`, ackedSeq)
	if err != nil {
		return fmt.Errorf("ack queued batches <= %d: %w", ackedSeq, err)
	}
	return nil
}

// Count returns the current number of un-acknowledged batches in the local buffer.
func (q *Queue) Count(ctx context.Context) (int, error) {
	var n int
	if err := q.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM queued_batches`).Scan(&n); err != nil {
		return 0, err
	}
	return n, nil
}

// SizeBytes returns the current on-disk size of the SQLite database including its WAL file.
func (q *Queue) SizeBytes() int64 {
	var total int64
	for _, path := range []string{q.dbPath, q.dbPath + "-wal"} {
		if info, err := os.Stat(path); err == nil {
			total += info.Size()
		}
	}
	return total
}

// SaveManifest caches the latest Central polling manifest locally for offline boot resilience.
func (q *Queue) SaveManifest(ctx context.Context, version int, manifestJSON string) error {
	_, err := q.db.ExecContext(ctx, `UPDATE proxy_state SET manifest_version = ?, manifest_json = ? WHERE id = 1`, version, manifestJSON)
	return err
}

// LoadManifest loads the cached manifest from SQLite.
func (q *Queue) LoadManifest(ctx context.Context) (int, string, error) {
	var version int
	var raw string
	err := q.db.QueryRowContext(ctx, `SELECT manifest_version, manifest_json FROM proxy_state WHERE id = 1`).Scan(&version, &raw)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, "", nil
	}
	return version, raw, err
}

func (q *Queue) enforceRetention(ctx context.Context) error {
	cutoff := time.Now().Add(-time.Duration(q.retentionDays) * 24 * time.Hour).Unix()
	if _, err := q.db.ExecContext(ctx, `DELETE FROM queued_batches WHERE collected_at < ?`, cutoff); err != nil {
		return err
	}

	if q.SizeBytes() > q.maxDiskBytes {
		// Ring buffer protection: prune oldest 10% of queued rows and reclaim freed pages
		_, _ = q.db.ExecContext(ctx, `
			DELETE FROM queued_batches WHERE seq IN (
				SELECT seq FROM queued_batches ORDER BY seq ASC LIMIT MAX(1, (SELECT COUNT(*) / 10 FROM queued_batches))
			)
		`)
		_, _ = q.db.ExecContext(ctx, `PRAGMA incremental_vacuum(64)`)
		_, _ = q.db.ExecContext(ctx, `PRAGMA wal_checkpoint(TRUNCATE)`)
	}
	return nil
}
