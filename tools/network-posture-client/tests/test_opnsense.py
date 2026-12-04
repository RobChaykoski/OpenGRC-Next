import json
import sys
import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import opengrc_network_posture as collector  # noqa: E402


FIXTURE = Path(__file__).parent / "fixtures" / "config.xml"
CAPTURED = datetime(2026, 12, 3, 10, 0, tzinfo=timezone.utc)


def build(supported=None, latest=None):
    root, raw = collector.load_config(FIXTURE)

    return collector.build_document(
        root,
        raw,
        FIXTURE,
        supported,
        captured_at=CAPTURED,
        latest_version=latest,
    )


class OpnsenseCollectorTest(unittest.TestCase):
    def test_it_emits_the_contract_and_the_expected_facts(self):
        document = build(["24.7", "25.1"], "24.7.11")

        self.assertEqual("opengrc.network-posture/v1", document["schema"])
        self.assertEqual("2026-12-03T10:00:00Z", document["capturedAt"])
        self.assertEqual("opnsense-config-xml", document["collector"]["profile"])

        device = document["devices"][0]

        self.assertEqual("edge-fw-01", device["identity"]["hostname"])
        self.assertEqual("24.7.11", device["identity"]["osVersion"])
        self.assertTrue(device["reachable"])
        self.assertTrue(device["config"]["hash"].startswith("sha256:"))

        facts = device["facts"]

        self.assertFalse(facts["management"]["telnetEnabled"])
        self.assertTrue(facts["management"]["webGuiHttps"])
        self.assertTrue(facts["management"]["sshEnabled"])
        self.assertEqual(2, facts["management"]["sshVersion"])
        self.assertEqual(2, facts["aaa"]["localUsers"])
        self.assertTrue(facts["aaa"]["rootPasswordSet"])
        self.assertTrue(facts["aaa"]["mfaEnabled"])
        self.assertEqual(10, facts["hardening"]["idleTimeoutMinutes"])
        self.assertTrue(facts["logging"]["remoteSyslog"])
        self.assertTrue(facts["logging"]["ntpEnabled"])
        self.assertEqual(2, facts["logging"]["ntpServerCount"])
        self.assertEqual(1, facts["policy"]["anyAnyPassRules"])
        self.assertEqual(4, facts["policy"]["ruleCount"])
        self.assertEqual("24.7.11", facts["firmware"]["version"])
        self.assertEqual("24.7", facts["firmware"]["series"])
        self.assertFalse(facts["firmware"]["endOfSupport"])
        self.assertTrue(facts["firmware"]["current"])
        self.assertEqual("24.7.11", facts["firmware"]["latestVersion"])
        self.assertEqual("ok", device["collection"]["configXml"]["status"])
        self.assertEqual("ok", device["collection"]["firmwareCurrent"]["status"])

    def test_any_any_count_ignores_disabled_and_block_rules(self):
        root, _ = collector.load_config(FIXTURE)

        self.assertEqual((1, 4), collector.count_any_any_pass_rules(root))

    def test_the_document_contains_no_secrets_from_config_xml(self):
        rendered = json.dumps(build(["24.7"]))

        for secret in (
            "FIXTUREROOTHASH",
            "FIXTUREADMINHASH",
            "SUPERSECRETPSK",
            "JBSWY3DPEHPK3PXP",
        ):
            self.assertNotIn(secret, rendered)

    def test_missing_fields_are_omitted_instead_of_defaulted_to_false(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "config.xml"
            path.write_text(
                "<?xml version=\"1.0\"?><opnsense><system><hostname>minimal-fw</hostname></system></opnsense>",
                encoding="utf-8",
            )

            root, raw = collector.load_config(path)
            document = collector.build_document(root, raw, path, captured_at=CAPTURED)

        device = document["devices"][0]
        facts = device["facts"]

        self.assertEqual("minimal-fw", device["identity"]["hostname"])
        self.assertFalse(facts["management"]["telnetEnabled"])
        self.assertNotIn("webGuiHttps", facts["management"])
        self.assertNotIn("sshEnabled", facts["management"])
        self.assertNotIn("mfaEnabled", facts["aaa"])
        self.assertNotIn("ntpEnabled", facts["logging"])
        self.assertNotIn("anyAnyPassRules", facts["policy"])
        self.assertEqual("unavailable", device["collection"]["users"]["status"])
        self.assertEqual("unavailable", device["collection"]["firewall"]["status"])
        self.assertEqual("unavailable", device["collection"]["totp"]["status"])
        self.assertEqual("unavailable", device["collection"]["firmwareEol"]["status"])

    def test_firmware_support_uses_the_supplied_series(self):
        self.assertTrue(build(["25.1"])["devices"][0]["facts"]["firmware"]["endOfSupport"])
        self.assertFalse(build(["24.7"])["devices"][0]["facts"]["firmware"]["endOfSupport"])

        # Without a series list the fact is absent and the rule stays Unknown.
        self.assertNotIn("endOfSupport", build()["devices"][0]["facts"]["firmware"])

    def test_firmware_current_requires_a_latest_version_flag(self):
        self.assertTrue(build(["24.7"], "24.7.11")["devices"][0]["facts"]["firmware"]["current"])
        self.assertFalse(build(["24.7"], "25.1")["devices"][0]["facts"]["firmware"]["current"])
        self.assertNotIn("current", build(["24.7"])["devices"][0]["facts"]["firmware"])
        self.assertEqual(
            "unavailable",
            build(["24.7"])["devices"][0]["collection"]["firmwareCurrent"]["status"],
        )

    def test_a_doctype_is_rejected_before_parsing(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "config.xml"
            path.write_text(
                "<!DOCTYPE opnsense [<!ENTITY xxe SYSTEM \"file:///etc/passwd\">]><opnsense/>",
                encoding="utf-8",
            )

            with self.assertRaises(ValueError):
                collector.load_config(path)

    def test_the_cli_writes_one_document(self):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "network-posture.json"
            code = collector.main(
                [
                    "--config",
                    str(FIXTURE),
                    "--out",
                    str(output),
                    "--supported-series",
                    "24.7",
                    "--latest-version",
                    "24.7.11",
                    "--quiet",
                ]
            )

            self.assertEqual(0, code)

            document = json.loads(output.read_text(encoding="utf-8"))

            self.assertEqual("edge-fw-01", document["devices"][0]["identity"]["hostname"])


if __name__ == "__main__":
    unittest.main()
