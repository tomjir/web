# Simple Vote

A local, single-choice voting app. It requires Python 3 and no additional packages.

From this directory, run:

```powershell
python server.py
```

Open http://127.0.0.1:8000. Create a question with 2–10 answers, then select an answer and cast a vote. Repeat votes are allowed. Creating a new poll replaces the current poll, but previous polls and votes remain in `data/votes.json`. Stop the server with Ctrl+C.

The app listens only on this computer and has no admin login. Anyone with access to the app can create polls or vote. It is not designed for network hosting, preventing repeat votes, or sensitive ballots. The data file is excluded from Git; back it up separately if needed.
