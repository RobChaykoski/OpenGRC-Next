package agent

import (
	"strings"
	"testing"
)

func TestCanonicalJSONSortsKeysAndKeepsUTF8(t *testing.T) {
	value := map[string]any{
		"b": "Zażółć / 123",
		"a": map[string]any{"z": 1, "a": "<tag>"},
	}
	got, err := CanonicalJSON(value)
	if err != nil {
		t.Fatalf("CanonicalJSON returned error: %v", err)
	}
	want := `{"a":{"a":"<tag>","z":1},"b":"Zażółć / 123"}`
	if string(got) != want {
		t.Fatalf("canonical JSON = %s, want %s", got, want)
	}
}

func TestDigestIsStable(t *testing.T) {
	_, a, err := Digest(map[string]any{"a": 1, "b": "x/y"})
	if err != nil {
		t.Fatal(err)
	}
	_, b, err := Digest(map[string]any{"b": "x/y", "a": 1})
	if err != nil {
		t.Fatal(err)
	}
	if a != b {
		t.Fatalf("digest changed with key order: %s vs %s", a, b)
	}
	if len(a) != 64 || strings.Contains(a, " ") {
		t.Fatalf("unexpected digest %q", a)
	}
}
