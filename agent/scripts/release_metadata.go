package main

import (
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"sort"
	"strings"
	"time"
)

type artifact struct {
	Name   string `json:"name"`
	OS     string `json:"os"`
	Arch   string `json:"arch"`
	Size   int64  `json:"size"`
	SHA256 string `json:"sha256"`
}

type signing struct {
	Status          string `json:"status"`
	ProductionReady bool   `json:"productionReady"`
	Note            string `json:"note"`
}

type sbomRef struct {
	File   string `json:"file"`
	Format string `json:"format"`
	SHA256 string `json:"sha256"`
}

type manifest struct {
	Schema    string     `json:"schema"`
	Version   string     `json:"version"`
	Commit    string     `json:"commit"`
	BuiltAt   string     `json:"builtAt"`
	GoVersion string     `json:"goVersion"`
	Signing   signing    `json:"signing"`
	SBOM      sbomRef    `json:"sbom"`
	Artifacts []artifact `json:"artifacts"`
}

type cdxComponent struct {
	Type    string `json:"type"`
	Name    string `json:"name"`
	Version string `json:"version,omitempty"`
	PURL    string `json:"purl,omitempty"`
}

type cdxDependency struct {
	Ref       string   `json:"ref"`
	DependsOn []string `json:"dependsOn,omitempty"`
}

type cdxTool struct {
	Type    string `json:"type"`
	Name    string `json:"name"`
	Version string `json:"version"`
}

type cdxMetadata struct {
	Timestamp string       `json:"timestamp"`
	Tools     cdxTools     `json:"tools"`
	Component cdxComponent `json:"component"`
}

type cdxTools struct {
	Components []cdxTool `json:"components"`
}

type cdxDocument struct {
	BOMFormat    string          `json:"bomFormat"`
	SpecVersion  string          `json:"specVersion"`
	SerialNumber string          `json:"serialNumber"`
	Version      int             `json:"version"`
	Metadata     cdxMetadata     `json:"metadata"`
	Components   []cdxComponent  `json:"components"`
	Dependencies []cdxDependency `json:"dependencies"`
}

type goModule struct {
	Path    string
	Version string
	Main    bool
	Replace *goModule
}

func main() {
	dir := flag.String("dir", "dist/release", "release output directory")
	version := flag.String("version", "0.1.0-dev", "release version")
	commit := flag.String("commit", "unknown", "source commit")
	signingStatus := flag.String("signing-status", "unsigned-pilot", "signing status label")
	flag.Parse()

	if *signingStatus != "unsigned-pilot" {
		fmt.Fprintf(os.Stderr, "unsupported signing status %q; this script only emits unsigned-pilot artifacts\n", *signingStatus)
		os.Exit(2)
	}
	if _, err := os.Stat(*dir); err != nil {
		fmt.Fprintf(os.Stderr, "release directory error: %v\n", err)
		os.Exit(1)
	}

	builtAt := time.Now().UTC().Format(time.RFC3339)
	artifacts, err := collectArtifacts(*dir)
	if err != nil {
		fmt.Fprintf(os.Stderr, "collect artifacts: %v\n", err)
		os.Exit(1)
	}
	if len(artifacts) == 0 {
		fmt.Fprintln(os.Stderr, "no release artifacts found")
		os.Exit(1)
	}

	goVersion := runtime.Version()
	sbomName := "opengrc-agent-sbom.cdx.json"
	sbomBytes, err := buildSBOM(*version, builtAt, goVersion)
	if err != nil {
		fmt.Fprintf(os.Stderr, "build SBOM: %v\n", err)
		os.Exit(1)
	}
	sbomPath := filepath.Join(*dir, sbomName)
	if err := os.WriteFile(sbomPath, sbomBytes, 0o644); err != nil {
		fmt.Fprintf(os.Stderr, "write SBOM: %v\n", err)
		os.Exit(1)
	}

	m := manifest{
		Schema:    "opengrc.endpoint-agent-release/v1",
		Version:   *version,
		Commit:    *commit,
		BuiltAt:   builtAt,
		GoVersion: goVersion,
		Signing: signing{
			Status:          *signingStatus,
			ProductionReady: false,
			Note:            "Pilot/lab artifacts only. Authenticode, macOS notarization and signed package repositories per ADR 0079 are not implemented.",
		},
		SBOM: sbomRef{
			File:   sbomName,
			Format: "CycloneDX 1.5",
			SHA256: sha256Bytes(sbomBytes),
		},
		Artifacts: artifacts,
	}
	manifestName := "release-manifest.json"
	manifestBytes, err := json.MarshalIndent(m, "", "  ")
	if err != nil {
		fmt.Fprintf(os.Stderr, "encode manifest: %v\n", err)
		os.Exit(1)
	}
	manifestBytes = append(manifestBytes, '\n')
	if err := os.WriteFile(filepath.Join(*dir, manifestName), manifestBytes, 0o644); err != nil {
		fmt.Fprintf(os.Stderr, "write manifest: %v\n", err)
		os.Exit(1)
	}

	hashes := map[string]string{
		sbomName:     m.SBOM.SHA256,
		manifestName: sha256Bytes(manifestBytes),
	}
	for _, a := range artifacts {
		hashes[a.Name] = a.SHA256
	}
	if err := writeChecksums(filepath.Join(*dir, "SHA256SUMS"), hashes); err != nil {
		fmt.Fprintf(os.Stderr, "write checksums: %v\n", err)
		os.Exit(1)
	}

	fmt.Printf("manifest=%s artifacts=%d sbom=%s signing=%s\n", filepath.Join(*dir, manifestName), len(artifacts), filepath.Join(*dir, sbomName), *signingStatus)
}

func collectArtifacts(dir string) ([]artifact, error) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, err
	}
	result := []artifact{}
	for _, entry := range entries {
		if !entry.IsDir() {
			continue
		}
		parts := strings.SplitN(entry.Name(), "-", 2)
		if len(parts) != 2 {
			continue
		}
		sub := filepath.Join(dir, entry.Name())
		files, err := os.ReadDir(sub)
		if err != nil {
			return nil, err
		}
		for _, f := range files {
			if f.IsDir() {
				continue
			}
			full := filepath.Join(sub, f.Name())
			sum, size, err := fileSHA256(full)
			if err != nil {
				return nil, err
			}
			result = append(result, artifact{
				Name:   filepath.ToSlash(filepath.Join(entry.Name(), f.Name())),
				OS:     parts[0],
				Arch:   parts[1],
				Size:   size,
				SHA256: sum,
			})
		}
	}
	sort.Slice(result, func(i, j int) bool { return result[i].Name < result[j].Name })
	return result, nil
}

func buildSBOM(version, builtAt, goVersion string) ([]byte, error) {
	rootName := "github.com/opengrc/opengrc/agent"
	rootPurl := "pkg:golang/" + rootName + "@" + version
	stdlibPurl := "pkg:golang/stdlib@" + goVersion
	components := []cdxComponent{{
		Type:    "framework",
		Name:    "Go standard library",
		Version: goVersion,
		PURL:    stdlibPurl,
	}}
	dependsOn := []string{stdlibPurl}
	for _, mod := range listModules() {
		if mod.Main || mod.Path == "" {
			continue
		}
		v := strings.TrimPrefix(mod.Version, "v")
		if v == "" {
			v = "0.0.0"
		}
		purl := "pkg:golang/" + mod.Path + "@" + mod.Version
		components = append(components, cdxComponent{
			Type:    "library",
			Name:    mod.Path,
			Version: mod.Version,
			PURL:    purl,
		})
		dependsOn = append(dependsOn, purl)
	}
	doc := cdxDocument{
		BOMFormat:    "CycloneDX",
		SpecVersion:  "1.5",
		SerialNumber: "urn:uuid:" + uuidV4(),
		Version:      1,
		Metadata: cdxMetadata{
			Timestamp: builtAt,
			Tools: cdxTools{Components: []cdxTool{{
				Type:    "application",
				Name:    "opengrc-agent-release",
				Version: "1",
			}}},
			Component: cdxComponent{
				Type:    "application",
				Name:    "opengrc-agent",
				Version: version,
				PURL:    rootPurl,
			},
		},
		Components: components,
		Dependencies: []cdxDependency{{
			Ref:       rootPurl,
			DependsOn: dependsOn,
		}},
	}
	raw, err := json.MarshalIndent(doc, "", "  ")
	if err != nil {
		return nil, err
	}
	return append(raw, '\n'), nil
}

func listModules() []goModule {
	out, err := exec.Command("go", "list", "-m", "-json", "all").Output()
	if err != nil {
		return nil
	}
	mods := []goModule{}
	dec := json.NewDecoder(bytes.NewReader(out))
	for {
		var m goModule
		if err := dec.Decode(&m); err != nil {
			if err == io.EOF {
				break
			}
			return mods
		}
		mods = append(mods, m)
	}
	return mods
}

func fileSHA256(path string) (string, int64, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", 0, err
	}
	defer f.Close()
	h := sha256.New()
	n, err := io.Copy(h, f)
	if err != nil {
		return "", 0, err
	}
	return hex.EncodeToString(h.Sum(nil)), n, nil
}

func sha256Bytes(data []byte) string {
	sum := sha256.Sum256(data)
	return hex.EncodeToString(sum[:])
}

func writeChecksums(path string, hashes map[string]string) error {
	names := make([]string, 0, len(hashes))
	for name := range hashes {
		names = append(names, name)
	}
	sort.Strings(names)
	var b strings.Builder
	for _, name := range names {
		fmt.Fprintf(&b, "%s  %s\n", hashes[name], name)
	}
	return os.WriteFile(path, []byte(b.String()), 0o644)
}

func uuidV4() string {
	var b [16]byte
	if _, err := rand.Read(b[:]); err != nil {
		return "00000000-0000-4000-8000-000000000000"
	}
	b[6] = (b[6] & 0x0f) | 0x40
	b[8] = (b[8] & 0x3f) | 0x80
	return fmt.Sprintf("%x-%x-%x-%x-%x", b[0:4], b[4:6], b[6:8], b[8:10], b[10:16])
}
