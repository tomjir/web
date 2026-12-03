import json
import os
import tempfile
import threading
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path


ROOT = Path(__file__).resolve().parent
DATA_FILE = ROOT / "data" / "votes.json"
ASSETS = {
    "/": ("index.html", "text/html; charset=utf-8"),
    "/style.css": ("style.css", "text/css; charset=utf-8"),
    "/app.js": ("app.js", "text/javascript; charset=utf-8"),
}
MAX_BODY = 16_384


class VoteServer(ThreadingHTTPServer):
    def __init__(self, address, data_file=DATA_FILE):
        super().__init__(address, VoteHandler)
        self.data_file = Path(data_file)
        self.lock = threading.Lock()

    def read_data(self):
        if not self.data_file.exists():
            return {"polls": []}
        with self.data_file.open(encoding="utf-8") as file:
            try:
                return json.load(file)
            except json.JSONDecodeError as error:
                raise OSError("The votes file contains invalid JSON.") from error

    def write_data(self, data):
        self.data_file.parent.mkdir(parents=True, exist_ok=True)
        temp_path = None
        try:
            with tempfile.NamedTemporaryFile(
                mode="w", encoding="utf-8", dir=self.data_file.parent, delete=False
            ) as file:
                temp_path = Path(file.name)
                json.dump(data, file, ensure_ascii=False, indent=2)
                file.write("\n")
                file.flush()
                os.fsync(file.fileno())
            os.replace(temp_path, self.data_file)
        finally:
            if temp_path is not None and temp_path.exists():
                temp_path.unlink()


class VoteHandler(BaseHTTPRequestHandler):
    server: VoteServer

    def respond(self, status, body, content_type="application/json; charset=utf-8"):
        if isinstance(body, dict):
            body = json.dumps(body, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.end_headers()
        self.wfile.write(body)

    def valid_host(self):
        return self.headers.get("Host") == f"127.0.0.1:{self.server.server_port}"

    def do_GET(self):
        if not self.valid_host():
            self.respond(403, {"error": "Invalid host."})
            return
        try:
            if self.path == "/api/poll":
                with self.server.lock:
                    polls = self.server.read_data()["polls"]
                    poll = polls[-1] if polls else None
                self.respond(200, {"poll": poll})
            elif self.path in ASSETS:
                filename, content_type = ASSETS[self.path]
                self.respond(200, (ROOT / filename).read_bytes(), content_type)
            else:
                self.respond(404, {"error": "Not found."})
        except (OSError, ValueError, KeyError) as error:
            self.log_error("Could not read app data: %s", error)
            self.respond(500, {"error": "Could not read app data. Check the server log."})

    def do_POST(self):
        expected_origin = f"http://127.0.0.1:{self.server.server_port}"
        if not self.valid_host() or self.headers.get("Origin") != expected_origin:
            self.respond(403, {"error": "Invalid origin."})
            return
        if self.path not in ("/api/poll", "/api/vote"):
            self.respond(404, {"error": "Not found."})
            return
        try:
            length = int(self.headers.get("Content-Length", "0"))
            if length <= 0 or length > MAX_BODY:
                raise ValueError("Invalid request size.")
            if self.headers.get_content_type() != "application/json":
                raise ValueError("Expected JSON.")
            payload = json.loads(self.rfile.read(length))
            if not isinstance(payload, dict):
                raise ValueError("Expected a JSON object.")
            with self.server.lock:
                data = self.server.read_data()
                if self.path == "/api/poll":
                    question = payload.get("question")
                    options = payload.get("options")
                    if not isinstance(question, str) or not 1 <= len(question.strip()) <= 200:
                        raise ValueError("Enter a question of up to 200 characters.")
                    if (
                        not isinstance(options, list)
                        or not 2 <= len(options) <= 10
                        or any(not isinstance(option, str) or not 1 <= len(option.strip()) <= 100 for option in options)
                    ):
                        raise ValueError("Enter 2 to 10 options, each up to 100 characters.")
                    options = [option.strip() for option in options]
                    if len({option.casefold() for option in options}) != len(options):
                        raise ValueError("Answer options must be different.")
                    poll = {
                        "id": uuid.uuid4().hex,
                        "question": question.strip(),
                        "options": options,
                        "votes": [],
                    }
                    data["polls"].append(poll)
                else:
                    polls = data["polls"]
                    if not polls or payload.get("pollId") != polls[-1]["id"]:
                        self.respond(409, {"error": "The poll has changed. Please choose again."})
                        return
                    poll = polls[-1]
                    choice = payload.get("choice")
                    if type(choice) is not int or not 0 <= choice < len(poll["options"]):
                        raise ValueError("Choose a valid answer.")
                    poll["votes"].append(choice)
                self.server.write_data(data)
            self.respond(200, {"poll": poll})
        except (ValueError, UnicodeDecodeError) as error:
            self.respond(400, {"error": str(error)})
        except (OSError, KeyError, TypeError) as error:
            self.log_error("Could not save app data: %s", error)
            self.respond(500, {"error": "Could not save app data. Check the server log."})


if __name__ == "__main__":
    with VoteServer(("127.0.0.1", 8000)) as server:
        print("Voting app: http://127.0.0.1:8000", flush=True)
        try:
            server.serve_forever()
        except KeyboardInterrupt:
            print("\nStopping the voting app.")
