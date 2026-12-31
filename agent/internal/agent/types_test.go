package agent

import (
	"strings"
	"testing"
)

func TestBoundedBufferRejectsOversizedCommandOutput(t *testing.T) {
	b := &boundedBuffer{limit: 8}
	if _, err := b.Write([]byte("1234")); err != nil {
		t.Fatalf("initial write failed: %v", err)
	}
	if _, err := b.Write([]byte("56789")); err == nil || !strings.Contains(err.Error(), "exceeds limit") {
		t.Fatalf("oversized write error = %v", err)
	}
	if b.buf.Len() != 4 {
		t.Fatalf("oversized write changed buffer length to %d", b.buf.Len())
	}
}
