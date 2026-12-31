package main

import (
	"bytes"
	"crypto/mldsa"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"strings"
	"testing"
)

func TestRunVerifiesMLDSA65Signature(t *testing.T) {
	priv, err := mldsa.GenerateKey(mldsa.MLDSA65())
	if err != nil {
		t.Fatal(err)
	}
	msg := []byte("opengrc.agent.renew/v1\n1\nnonce")
	sig, err := priv.Sign(rand.Reader, msg, nil)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := json.Marshal(request{
		PublicKey: base64.StdEncoding.EncodeToString(priv.PublicKey().Bytes()),
		Message:   base64.StdEncoding.EncodeToString(msg),
		Signature: base64.StdEncoding.EncodeToString(sig),
	})
	var out bytes.Buffer
	if code := run(bytes.NewReader(body), &out); code != 0 {
		t.Fatalf("expected valid signature, code=%d out=%q", code, out.String())
	}
	if !strings.Contains(out.String(), `"valid":true`) {
		t.Fatalf("unexpected output %q", out.String())
	}

	msg[0] ^= 0xff
	tampered, _ := json.Marshal(request{
		PublicKey: base64.StdEncoding.EncodeToString(priv.PublicKey().Bytes()),
		Message:   base64.StdEncoding.EncodeToString(msg),
		Signature: base64.StdEncoding.EncodeToString(sig),
	})
	out.Reset()
	if code := run(bytes.NewReader(tampered), &out); code != 1 {
		t.Fatalf("expected invalid signature, code=%d out=%q", code, out.String())
	}
}

func TestRunRejectsMalformedInput(t *testing.T) {
	var out bytes.Buffer
	if code := run(strings.NewReader(`{"public_key":"bad"}`), &out); code != 2 {
		t.Fatalf("expected usage error, got %d", code)
	}
}
