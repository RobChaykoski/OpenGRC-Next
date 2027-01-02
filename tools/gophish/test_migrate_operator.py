import sqlite3
import tempfile
import unittest
from pathlib import Path

from migrate_operator import OWNERSHIP_TABLES, describe_plan


class DescribePlanTest(unittest.TestCase):
    def make_db(self, path: Path) -> None:
        con = sqlite3.connect(path)
        con.execute("create table users (id integer primary key, username text, role_id integer)")
        con.executemany(
            "insert into users (id, username, role_id) values (?, ?, ?)",
            [(1, "admin", 1), (2, "old-reader", 2)],
        )
        for table in OWNERSHIP_TABLES:
            con.execute(f"create table {table} (id integer primary key, user_id integer)")
        con.executemany("insert into campaigns (user_id) values (?)", [(1,), (1,)])
        con.executemany("insert into groups (user_id) values (?)", [(1,), (1,), (1,)])
        con.commit()
        con.close()

    def test_plan_reports_existing_users_and_ownership_moves_without_mutation(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            db = Path(tmp) / "gophish.db"
            self.make_db(db)

            plan = describe_plan(str(db), "awareness-operator")

            self.assertEqual(plan["adminId"], 1)
            self.assertIsNone(plan["existingOperator"])
            self.assertEqual(plan["ownershipMoves"]["campaigns"], 2)
            self.assertEqual(plan["ownershipMoves"]["groups"], 3)
            self.assertEqual(plan["ownershipMoves"]["templates"], 0)
            self.assertEqual([u["username"] for u in plan["users"]], ["admin", "old-reader"])

    def test_plan_detects_an_existing_operator(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            db = Path(tmp) / "gophish.db"
            self.make_db(db)
            con = sqlite3.connect(db)
            con.execute("insert into users (id, username, role_id) values (3, 'awareness-operator', 2)")
            con.execute("insert into campaigns (user_id) values (3)")
            con.commit()
            con.close()

            plan = describe_plan(str(db), "awareness-operator")

            self.assertEqual(plan["existingOperator"], {"id": 3, "username": "awareness-operator", "roleId": 2})
            self.assertEqual(plan["ownershipMoves"]["campaigns"], 2)


if __name__ == "__main__":
    unittest.main()
