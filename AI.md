# AI-assisted work disclosure

## Tool used

- GitHub Copilot in this VS Code session was used to inspect the project and make corrections.
- I also used Claude (chat, not in the editor) to review the project against the task brief and identify gaps, including the response-format bug, missing Horizon setup, throttle releases consuming job attempts, and the missing HTTP client. I made and verified the code changes myself with Copilot's help.

## What was checked

- Reviewed the Laravel models, profile payload normalizer, refresh job, simulator, scheduler, queue configuration, migrations, tests, and README.
- Ran the isolated broken-handler test and observed the expected failure: `0` was stored where `120000` was expected. T
- Ran a live five-profile 429 burst plus a healthy profile under Horizon. 


