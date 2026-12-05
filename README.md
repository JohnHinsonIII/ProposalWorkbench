# Proposal Workbench

Proof of concept for a federal proposal management application. It ingests a solicitation (RFP, attachments, amendments), shreds it into requirements, builds a live compliance matrix, and checks drafts for the gaps that keep proposals at "Acceptable."

This is a standalone single-file HTML app (`index.html`). It is designed to be converted into a Muster-style PHP/SQLite multi-user application.

## Quick start

1. Open `index.html` in a browser.
2. Pick a demo user (demo mode, no passwords).
3. Click **Load sample RFP + demo data**.
4. Go to **Documents** and click **Upload sample Amendment 0001** to see amendment impact analysis.

Data is stored in the browser (localStorage). Use **Data & Migration → Export** to back it up.

## Features

| Module | What it does |
| --- | --- |
| Intake & shredding | Parses PDF, DOCX and TXT in the browser; extracts every "shall / must / will" statement with its source paragraph; detects key facts (due date, Q&A deadline, NAICS, set-aside, contract type, page limits, font, margins) |
| Compliance matrix | Three-way trace: Section L ↔ Section M ↔ PWS ↔ proposal location; owners, statuses, evidence; internal and submission exports (XLSX/CSV) |
| Amendments & Q&A | Redline against the current baseline; key-date and rule-change alerts; proposed matrix updates (add / update / retire); owner notifications; acknowledgment tracker; suggested clarification questions; Q&A log |
| Outline | Built from Section L volumes with Section M subfactors and PWS tasks; page budgets from Section L limits; Section M orphan detection |
| Drafts & gap check | Nine detectors from common technical-volume failures: SOW restating, M orphans, unproven claims, staffing mismatch, page breaches, cost/technical misalignment, floating win themes, passive voice, compliance drift |
| Pricing | LCATs, indirect rate build-up, wrap rate, staffing grid by task, base + option years, cost/technical realism check |
| Win themes, reviews, schedule | Themes tied to sections and proof; Pink/Red/Gold findings scored like evaluators; schedule back-planned from the due date |
| Users & roles | Admin, Proposal Manager, Volume Lead, Writer, Pricer, Reviewer, Viewer with a permission matrix |

## Conversion to PHP/SQLite

- Every read and write goes through `API.call(action, payload)`. In the PHP build, replace its body with `fetch('api.php?action=' + action, …)` and port each `Handlers[action]` to a PHP `switch` case.
- The SQLite schema, endpoint list and checklist are on the **Data & Migration** page and in [`docs/MIGRATION.md`](docs/MIGRATION.md).
- Target deployment: single `index.php` with `data/` and `logs/` folders.

## Known limits (POC)

- Extraction and linking use pattern matching and keyword similarity, not an LLM. Review the suggested links.
- Scanned PDFs need OCR first.
- PDF, DOCX and XLSX support load libraries from cdnjs; without internet, export falls back to CSV.
- Email notifications are queued, not sent.

## Sources that shaped the feature set

- [Deltek — Creating Winning GovCon Proposals](https://info.deltek.com/Creating-Winning-GovCon-Proposals)
- [Deltek — Government Proposal Pricing 101](https://info.deltek.com/Govt-Proposal-Pricing-101)
- [GovEagle — Technical Volume Common Gaps](https://www.goveagle.com/blog/technical-volume-common-gaps)
- [SAS-GPS — What Is a Proposal Compliance Matrix](https://sas-gps.com/blog/proposal-writing-tips/what-is-a-proposal-compliance-matrix/)
- [AcqNotes — Proposal Compliance Matrix](https://acqnotes.com/acqnote/tasks/proposal-compliance-matrix)
- [Contragenix — Proposal Compliance Matrix Explained](https://contragenix.com/proposal-compliance-matrix-explained/)
- [Responsive — Proposal Software](https://www.responsive.io/solutions/proposal-software)
- [ProposalBuild](https://proposalbuild.com/)
