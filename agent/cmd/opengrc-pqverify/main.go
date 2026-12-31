// Command opengrc-pqverify verifies one FIPS 204 ML-DSA-65 signature.
//
// It reads a JSON object on stdin:
//
//	{"public_key":"<base64>","message":"<base64>","signature":"<base64>"}
//
// and writes {"valid":true} or {"valid":false}. It never logs its input.
package main

import (
	"crypto/mldsa"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"os"
)

type request struct {
	PublicKey string `json:"public_key"`
	Message   string `json:"message"`
	Signature string `json:"signature"`
}

type response struct {
	Valid bool `json:"valid"`
}

func main() {
	os.Exit(run(os.Stdin, os.Stdout))
}

func run(in io.Reader, out io.Writer) int {
	raw, err := io.ReadAll(io.LimitReader(in, 32<<10))
	if err != nil {
		return 2
	}
	var req request
	if err := json.Unmarshal(raw, &req); err != nil {
		return 2
	}
	pubBytes, err := base64.StdEncoding.DecodeString(req.PublicKey)
	if err != nil || len(pubBytes) != mldsa.MLDSA65().PublicKeySize() {
		return 2
	}
	sig, err := base64.StdEncoding.DecodeString(req.Signature)
	if err != nil || len(sig) != mldsa.MLDSA65().SignatureSize() {
		return 2
	}
	msg, err := base64.StdEncoding.DecodeString(req.Message)
	if err != nil {
		return 2
	}
	pub, err := mldsa.NewPublicKey(mldsa.MLDSA65(), pubBytes)
	if err != nil {
		return 2
	}
	valid := mldsa.Verify(pub, msg, sig, nil) == nil
	encoded, _ := json.Marshal(response{Valid: valid})
	_, _ = fmt.Fprintln(out, string(encoded))
	if valid {
		return 0
	}
	return 1
}
