import argparse
import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import posture_client  # noqa: E402


class ParseTests(unittest.TestCase):
    def test_systemd_running_services_only(self):
        output = (
            "ssh.service loaded active running OpenBSD Secure Shell server\n"
            "cron.service loaded active running Regular background program\n"
            "not-a-service loaded active running ignored\n"
        )

        services = posture_client.parse_systemd_services(output)

        self.assertEqual(2, len(services))
        self.assertEqual("ssh.service", services[0]["unit"])
        self.assertEqual("running", services[0]["sub"])
        self.assertEqual("OpenBSD Secure Shell server", services[0]["description"])

    def test_docker_json_lines(self):
        output = "\n".join([
            json.dumps({"Names": "openwebui", "Image": "ghcr.io/open-webui/open-webui:main", "State": "running", "Ports": "0.0.0.0:3000->8080/tcp", "ID": "abc123"}),
            "not json",
            json.dumps({"Names": "", "Image": "ignored"}),
        ])

        containers = posture_client.parse_docker_containers(output)

        self.assertEqual(1, len(containers))
        self.assertEqual("openwebui", containers[0]["name"])
        self.assertEqual("running", containers[0]["state"])

    def test_os_release_parser(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "os-release"
            path.write_text('PRETTY_NAME="Debian GNU/Linux 13"\nID=debian\nVERSION_ID="13"\n', encoding="utf-8")

            values = posture_client.read_os_release(str(path))

        self.assertEqual("Debian GNU/Linux 13", values["PRETTY_NAME"])
        self.assertEqual("debian", values["ID"])

    def test_a_command_that_does_not_run_is_unknown_not_empty(self):
        self.assertIsNone(posture_client._run(["opengrc-command-that-does-not-exist"]))

    def test_model_extension_is_not_a_generic_text_file(self):
        with tempfile.TemporaryDirectory() as directory:
            (Path(directory) / "notes.txt").write_text("hello", encoding="utf-8")
            (Path(directory) / "model.gguf").write_bytes(b"x" * 32)

            found, status = posture_client.model_files([directory])

        self.assertEqual('ok', status['status'])
        self.assertEqual(1, len(found))
        self.assertEqual("gguf", found[0]["format"])
        self.assertGreater(found[0]["sizeBytes"], 0)


class InventoryTests(unittest.TestCase):
    def test_inventory_has_the_contract_shape(self):
        with tempfile.TemporaryDirectory() as directory:
            args = argparse.Namespace(
                no_packages=True,
                max_packages=10,
                max_model_files=10,
                model_root=[directory],
            )

            inventory = posture_client.build_inventory(args)

        self.assertEqual(posture_client.SCHEMA, inventory["schema"])
        self.assertIn("asset", inventory)
        self.assertIn("applications", inventory)
        self.assertIn("aiRuntimes", inventory)
        self.assertIn("aiModels", inventory)
        self.assertIn("software", inventory)
        self.assertEqual(0, inventory["software"]["packageCount"])
        json.dumps(inventory)


if __name__ == "__main__":
    unittest.main()
