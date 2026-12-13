Prepare `/home/arslan/Documents/RRTRAVLES/workspace/code/travel-crm` as a clean Git repository root ready for `git@github.com:rao-hamza-sheharyar/RR-Travels-CRM.git`.

Follow these steps carefully:
1. Move any `.env` or `.env.backup*` files found inside `/home/arslan/Documents/RRTRAVLES/workspace/code/travel-crm` to `/home/arslan/Desktop/RR_Travels_CRM_Backup/extra-env-backups/` (creating the folder if needed). Never print secret values.
2. Check if `.git` is at `/home/arslan/Documents/RRTRAVLES/workspace/code/travel-crm`. If `.git` is in a parent folder, report where `.git` is located and re-initialize a fresh `main` branch directly inside `/home/arslan/Documents/RRTRAVLES/workspace/code/travel-crm` (after removing any `.git` inside `/home/arslan/Documents/RRTRAVLES/workspace/code/travel-crm`).
3. Keep the existing `.gitignore` intact, inspect its rules, and ensure `.env`, `.env.*` (except `!.env.example` and `!.env.*.example`), `.audit-venv/`, `*.zip`, `*.bak`, `*.backup`, `*.backup-*`, `*.paused`, and runtime `storage/` files are covered without committing local seed data or credentials.
4. Check for large or sensitive files (`public/ocr`, `id-card-assets*`, `*.zip`, `storage/`) and report any potential customer/staff ID images or large directories before staging.
5. Stage clean files, create a clean initial commit on `main`, set `origin` to `git@github.com:rao-hamza-sheharyar/RR-Travels-CRM.git`, and stop BEFORE running `git push` so the user can review `git status` and push manually.
