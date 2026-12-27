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

// Discontinuity records an auditable gap caused when local retention pruning drops oldest batches.
type Discontinuity struct {
	Reason         string `json:"reason"`
	DroppedFromSeq uint64 `json:"dropped_from_seq"`
	DroppedToSeq   uint64 `json:"dropped_to_seq"`
	DroppedCount   int64  `json:"dropped_count"`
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
		chain_generation INTEGER NOT NULL DEFAULT 1,
		last_seq INTEGER NOT NULL DEFAULT 0,
		last_chain_hash TEXT NOT NULL,
		manifest_version INTEGER NOT NULL DEFAULT 0,
		manifest_json TEXT NOT NULL DEFAULT '',
		pruned_from_seq INTEGER NOT NULL DEFAULT 0,
		pruned_to_seq INTEGER NOT NULL DEFAULT 0,
		pruned_count INTEGER NOT NULL DEFAULT 0,
		last_poll_epoch INTEGER NOT NULL DEFAULT 0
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

	CREATE TABLE IF NOT EXISTS quarantine_batches (
		seq INTEGER PRIMARY KEY,
		collected_at INTEGER NOT NULL,
		chain_hash TEXT NOT NULL,
		payload_raw TEXT NOT NULL,
		reason TEXT NOT NULL,
		quarantined_at INTEGER NOT NULL
	);
	`
	if _, err := q.db.Exec(schema); err != nil {
		return fmt.Errorf("migrate sqlite schema: %w", err)
	}

	// Safe additive migrations for pre-existing Fase 0 SQLite files
	for _, alter := range []string{
		`ALTER TABLE proxy_state ADD COLUMN chain_generation INTEGER NOT NULL DEFAULT 1`,
		`ALTER TABLE proxy_state ADD COLUMN pruned_from_seq INTEGER NOT NULL DEFAULT 0`,
		`ALTER TABLE proxy_state ADD COLUMN pruned_to_seq INTEGER NOT NULL DEFAULT 0`,
		`ALTER TABLE proxy_state ADD COLUMN pruned_count INTEGER NOT NULL DEFAULT 0`,
		`ALTER TABLE proxy_state ADD COLUMN last_poll_epoch INTEGER NOT NULL DEFAULT 0`,
	} {
		_, _ = q.db.Exec(alter)
	}

	_, err := q.db.Exec(
		`INSERT OR IGNORE INTO proxy_state (id, chain_generation, last_seq, last_chain_hash) VALUES (1, 1, 0, ?)`,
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

// ChainGeneration returns the current local chain generation epoch.
func (q *Queue) ChainGeneration(ctx context.Context) (uint64, error) {
	var gen uint64
	if err := q.db.QueryRowContext(ctx, `SELECT chain_generation FROM proxy_state WHERE id = 1`).Scan(&gen); err != nil {
		return 1, err
	}
	if gen == 0 {
		return 1, nil
	}
	return gen, nil
}

// LastPollEpoch returns the Unix timestamp of the most recently enqueued local poll cycle (0 if none).
func (q *Queue) LastPollEpoch(ctx context.Context) (int64, error) {
	var epoch int64
	if err := q.db.QueryRowContext(ctx, `SELECT last_poll_epoch FROM proxy_state WHERE id = 1`).Scan(&epoch); err != nil {
		return 0, err
	}
	return epoch, nil
}

// ResetChain resets the local sequence and hash anchor for a new chain_generation (e.g. after Central Re-sync).
func (q *Queue) ResetChain(ctx context.Context, newGeneration uint64) error {
	if newGeneration == 0 {
		newGeneration = 1
	}
	tx, err := q.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer func() { _ = tx.Rollback() }()

	if _, err := tx.ExecContext(ctx, `DELETE FROM queued_batches`); err != nil {
		return err
	}
	if _, err := tx.ExecContext(ctx, `
		UPDATE proxy_state
		SET chain_generation = ?, last_seq = 0, last_chain_hash = ?, pruned_from_seq = 0, pruned_to_seq = 0, pruned_count = 0
		WHERE id = 1
	`, newGeneration, crypto.GenesisHash); err != nil {
		return err
	}
	return tx.Commit()
}

// PendingDiscontinuity returns a Discontinuity checkpoint if retention pruning dropped un-acked batches.
func (q *Queue) PendingDiscontinuity(ctx context.Context) (*Discontinuity, error) {
	var fromSeq, toSeq uint64
	var count int64
	err := q.db.QueryRowContext(ctx, `
		SELECT pruned_from_seq, pruned_to_seq, pruned_count FROM proxy_state WHERE id = 1
	`).Scan(&fromSeq, &toSeq, &count)
	if err != nil {
		return nil, err
	}
	if count <= 0 || toSeq == 0 {
		return nil, nil
	}
	return &Discontinuity{
		Reason:         "retention_pruned",
		DroppedFromSeq: fromSeq,
		DroppedToSeq:   toSeq,
		DroppedCount:   count,
	}, nil
}

// ClearDiscontinuity resets pending discontinuity counters once Central acknowledges the post-gap batch.
func (q *Queue) ClearDiscontinuity(ctx context.Context) error {
	_, err := q.db.ExecContext(ctx, `UPDATE proxy_state SET pruned_from_seq = 0, pruned_to_seq = 0, pruned_count = 0 WHERE id = 1`)
	return err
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

	_, err = tx.ExecContext(ctx, `UPDATE proxy_state SET last_seq = ?, last_chain_hash = ?, last_poll_epoch = ? WHERE id = 1`, nextSeq, chainHash, collectedAt)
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

// PruneOldest removes the oldest n batches and records an auditable discontinuity marker.
func (q *Queue) PruneOldest(ctx context.Context, n int) (int64, error) {
	if n <= 0 {
		return 0, nil
	}

	var minSeq, maxSeq sql.NullInt64
	var cnt int64
	err := q.db.QueryRowContext(ctx, `
		SELECT MIN(seq), MAX(seq), COUNT(*) FROM (
			SELECT seq FROM queued_batches ORDER BY seq ASC LIMIT ?
		)
	`, n).Scan(&minSeq, &maxSeq, &cnt)
	if err != nil || cnt == 0 || !minSeq.Valid || !maxSeq.Valid {
		return 0, err
	}

	if _, err := q.db.ExecContext(ctx, `DELETE FROM queued_batches WHERE seq <= ?`, maxSeq.Int64); err != nil {
		return 0, err
	}

	_, err = q.db.ExecContext(ctx, `
		UPDATE proxy_state
		SET pruned_from_seq = CASE WHEN pruned_from_seq = 0 THEN ? ELSE MIN(pruned_from_seq, ?) END,
		    pruned_to_seq = MAX(pruned_to_seq, ?),
		    pruned_count = pruned_count + ?
		WHERE id = 1
	`, minSeq.Int64, minSeq.Int64, maxSeq.Int64, cnt)
	_, _ = q.db.ExecContext(ctx, `PRAGMA incremental_vacuum(64)`)
	_, _ = q.db.ExecContext(ctx, `PRAGMA wal_checkpoint(TRUNCATE)`)

	return cnt, err
}

// QuarantineCount returns the number of permanently rejected batches moved to quarantine.
func (q *Queue) QuarantineCount(ctx context.Context) (int64, error) {
	var cnt int64
	err := q.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM quarantine_batches`).Scan(&cnt)
	return cnt, err
}

// Quarantine moves a permanently rejected batch out of the active FIFO queue so
// subsequent healthy batches are never deadlocked, and records an auditable discontinuity.
func (q *Queue) Quarantine(ctx context.Context, seq uint64, reason string) error {
	tx, err := q.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer func() { _ = tx.Rollback() }()

	var collectedAt int64
	var chainHash, payloadRaw string
	err = tx.QueryRowContext(
		ctx,
		`SELECT collected_at, chain_hash, payload_raw FROM queued_batches WHERE seq = ?`,
		seq,
	).Scan(&collectedAt, &chainHash, &payloadRaw)
	if errors.Is(err, sql.ErrNoRows) {
		return nil
	}
	if err != nil {
		return err
	}

	if _, err := tx.ExecContext(
		ctx,
		`INSERT OR REPLACE INTO quarantine_batches (seq, collected_at, chain_hash, payload_raw, reason, quarantined_at) VALUES (?, ?, ?, ?, ?, ?)`,
		seq, collectedAt, chainHash, payloadRaw, reason, time.Now().Unix(),
	); err != nil {
		return err
	}

	if _, err := tx.ExecContext(ctx, `DELETE FROM queued_batches WHERE seq = ?`, seq); err != nil {
		return err
	}

	if _, err := tx.ExecContext(ctx, `
		UPDATE proxy_state
		SET pruned_from_seq = CASE WHEN pruned_from_seq = 0 OR ? < pruned_from_seq THEN ? ELSE pruned_from_seq END,
		    pruned_to_seq = CASE WHEN ? > pruned_to_seq THEN ? ELSE pruned_to_seq END,
		    pruned_count = pruned_count + 1
		WHERE id = 1
	`, seq, seq, seq, seq); err != nil {
		return err
	}

	return tx.Commit()
}

func (q *Queue) enforceRetention(ctx context.Context) error {
	cutoff := time.Now().Add(-time.Duration(q.retentionDays) * 24 * time.Hour).Unix()

	var minSeq, maxSeq sql.NullInt64
	var expiredCnt int64
	if err := q.db.QueryRowContext(ctx, `SELECT MIN(seq), MAX(seq), COUNT(*) FROM queued_batches WHERE collected_at < ?`, cutoff).Scan(&minSeq, &maxSeq, &expiredCnt); err == nil && expiredCnt > 0 && minSeq.Valid && maxSeq.Valid {
		if _, err := q.db.ExecContext(ctx, `DELETE FROM queued_batches WHERE seq <= ?`, maxSeq.Int64); err != nil {
			return err
		}
		_, _ = q.db.ExecContext(ctx, `
			UPDATE proxy_state
			SET pruned_from_seq = CASE WHEN pruned_from_seq = 0 THEN ? ELSE MIN(pruned_from_seq, ?) END,
			    pruned_to_seq = MAX(pruned_to_seq, ?),
			    pruned_count = pruned_count + ?
			WHERE id = 1
		`, minSeq.Int64, minSeq.Int64, maxSeq.Int64, expiredCnt)
	}

	if q.SizeBytes() > q.maxDiskBytes {
		total, _ := q.Count(ctx)
		pruneN := total / 10
		if pruneN < 1 {
			pruneN = 1
		}
		_, _ = q.PruneOldest(ctx, pruneN)
	}
	return nil
}
