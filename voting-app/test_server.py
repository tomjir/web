import json
import tempfile
import threading
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from server import VoteServer


class VoteAppTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.data_file = Path(self.temp.name) / "votes.json"
        self.server = VoteServer(("127.0.0.1", 0), self.data_file)
        self.thread = threading.Thread(target=self.server.serve_forever)
        self.thread.start()
        self.origin = f"http://127.0.0.1:{self.server.server_port}"

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join()
        self.temp.cleanup()

    def call(self, path, body=None, origin=None):
        headers = {}
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers = {"Content-Type": "application/json", "Origin": origin or self.origin}
        request = Request(self.origin + path, data=data, headers=headers)
        try:
            with urlopen(request) as response:
                return response.status, json.load(response)
        except HTTPError as error:
            return error.code, json.load(error)

    def test_vote_persistence_and_previous_poll(self):
        self.assertIsNone(self.call("/api/poll")[1]["poll"])
        poll = self.call("/api/poll", {"question": "Lunch?", "options": ["Soup", "Salad"]})[1]["poll"]
        for choice in [0, 0, 1]:
            self.assertEqual(self.call("/api/vote", {"pollId": poll["id"], "choice": choice})[0], 200)
        self.assertEqual(self.call("/api/poll")[1]["poll"]["votes"], [0, 0, 1])
        next_poll = self.call("/api/poll", {"question": "Next?", "options": ["Yes", "No"]})[1]["poll"]
        self.assertEqual(self.call("/api/vote", {"pollId": poll["id"], "choice": 0})[0], 409)
        with self.data_file.open(encoding="utf-8") as file:
            saved = json.load(file)["polls"]
        self.assertEqual(saved[0]["votes"], [0, 0, 1])
        self.assertEqual(saved[1]["id"], next_poll["id"])
        self.assertEqual(self.server.read_data()["polls"], saved)

    def test_invalid_input_and_origin(self):
        for payload in [
            {"question": "", "options": ["Yes", "No"]},
            {"question": "Question", "options": ["Yes"]},
            {"question": "Question", "options": ["Yes", " yes "]},
        ]:
            self.assertEqual(self.call("/api/poll", payload)[0], 400)
        poll = self.call("/api/poll", {"question": "Question", "options": ["Yes", "No"]})[1]["poll"]
        for choice in [True, -1, 2, "0"]:
            self.assertEqual(self.call("/api/vote", {"pollId": poll["id"], "choice": choice})[0], 400)
        self.assertEqual(self.call("/api/vote", {"pollId": poll["id"], "choice": 0}, "https://example.com")[0], 403)
        self.assertEqual(self.call("/api/poll")[1]["poll"]["votes"], [])

    def test_concurrent_votes_are_not_lost(self):
        poll = self.call("/api/poll", {"question": "Question", "options": ["Yes", "No"]})[1]["poll"]
        with ThreadPoolExecutor(max_workers=8) as executor:
            statuses = list(executor.map(
                lambda _: self.call("/api/vote", {"pollId": poll["id"], "choice": 1})[0],
                range(20),
            ))
        self.assertEqual(statuses, [200] * 20)
        self.assertEqual(self.call("/api/poll")[1]["poll"]["votes"], [1] * 20)

    def test_corrupt_file_is_reported_as_server_error(self):
        self.data_file.write_text("{", encoding="utf-8")
        self.assertEqual(self.call("/api/poll")[0], 500)
        self.assertEqual(self.call("/api/poll", {"question": "Question", "options": ["Yes", "No"]})[0], 500)
        self.assertEqual(self.data_file.read_text(encoding="utf-8"), "{")


if __name__ == "__main__":
    unittest.main()
