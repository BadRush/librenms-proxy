package storage

import (
	"context"
	"path/filepath"
	"testing"
	"time"

	"github.com/BadRush/librenms-proxy/agent/internal/crypto"
)

func TestSQLiteWALQueueFIFOPersistenceAndChainIntegrity(t *testing.T) {
	ctx := context.Background()
	dbPath := filepath.Join(t.TempDir(), "proxy-buffer.db")
	proxyUUID := "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"
	secret := "edge-signing-secret"

	q, err := Open(dbPath, proxyUUID, secret, 14, 128)
	if err != nil {
		t.Fatalf("open queue: %v", err)
	}

	baseTs := time.Now().Unix() - 1800
	var prevHash = crypto.GenesisHash
	for i := 1; i <= 5; i++ {
		ts := baseTs + int64(i*300)
		b, err := q.Enqueue(ctx, ts, []byte(`{"samples":[{"logical_hostname":"br-micro-rtr01"}]}`))
		if err != nil {
			t.Fatalf("enqueue %d: %v", i, err)
		}
		if b.Seq != uint64(i) {
			t.Fatalf("expected seq %d, got %d", i, b.Seq)
		}
		if b.PrevHash != prevHash {
			t.Fatalf("broken hash chain at seq %d", i)
		}
		prevHash = b.ChainHash
	}

	if err := q.SaveManifest(ctx, 7, `{"manifest_version":7,"devices":[]}`); err != nil {
		t.Fatalf("save manifest: %v", err)
	}
	if size := q.SizeBytes(); size <= 0 {
		t.Fatalf("expected positive SQLite WAL disk size, got %d", size)
	}
	if err := q.Close(); err != nil {
		t.Fatalf("close queue: %v", err)
	}

	// Simulate branch process restart / reboot -> WAL queue & manifest must survive!
	q2, err := Open(dbPath, proxyUUID, secret, 14, 128)
	if err != nil {
		t.Fatalf("reopen queue: %v", err)
	}
	defer q2.Close()

	ver, rawManifest, err := q2.LoadManifest(ctx)
	if err != nil || ver != 7 || rawManifest == "" {
		t.Fatalf("expected persisted manifest v7, got v=%d err=%v", ver, err)
	}

	items, err := q2.PeekFIFO(ctx, 10)
	if err != nil {
		t.Fatalf("peek fifo: %v", err)
	}
	if len(items) != 5 {
		t.Fatalf("expected 5 persisted batches, got %d", len(items))
	}
	lastEpoch, err := q2.LastPollEpoch(ctx)
	if err != nil || lastEpoch != items[len(items)-1].CollectedAt {
		t.Fatalf("expected LastPollEpoch=%d across reopen, got %d (err=%v)", items[len(items)-1].CollectedAt, lastEpoch, err)
	}
	for i, item := range items {
		if item.Seq != uint64(i+1) {
			t.Fatalf("expected strict FIFO seq %d, got %d", i+1, item.Seq)
		}
	}

	// ACK first 3 -> only seq 4 and 5 remain
	if err := q2.Ack(ctx, 3); err != nil {
		t.Fatalf("ack: %v", err)
	}
	remaining, err := q2.Count(ctx)
	if err != nil || remaining != 2 {
		t.Fatalf("expected 2 remaining batches, got %d (err=%v)", remaining, err)
	}

	// Test retention pruning discontinuity marker + ResetChain
	pruned, err := q2.PruneOldest(ctx, 1)
	if err != nil || pruned != 1 {
		t.Fatalf("expected 1 pruned batch, got %d err=%v", pruned, err)
	}
	disc, err := q2.PendingDiscontinuity(ctx)
	if err != nil || disc == nil || disc.DroppedFromSeq != 4 || disc.DroppedToSeq != 4 || disc.DroppedCount != 1 {
		t.Fatalf("unexpected discontinuity: %+v err=%v", disc, err)
	}
	if err := q2.ClearDiscontinuity(ctx); err != nil {
		t.Fatalf("clear discontinuity: %v", err)
	}
	if err := q2.ResetChain(ctx, 3); err != nil {
		t.Fatalf("reset chain: %v", err)
	}
	gen, err := q2.ChainGeneration(ctx)
	if err != nil || gen != 3 {
		t.Fatalf("expected chain generation 3, got %d err=%v", gen, err)
	}
	if cnt, _ := q2.Count(ctx); cnt != 0 {
		t.Fatalf("expected 0 batches after ResetChain, got %d", cnt)
	}
}
