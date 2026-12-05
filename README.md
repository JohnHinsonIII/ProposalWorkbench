# Proposal Workbench

Proof of concept for a federal proposal management application. It ingests a solicitation (RFP, attachments, amendments), shreds it into requirements, builds a live compliance matrix, and checks drafts for the gaps that keep proposals at "Acceptable."

Two builds live in this repo:

- **`index.html`**: standalone single-file POC. Data stays in the browser. Live demo (once GitHub Pages is on): https://johnhinsoniii.github.io/ProposalWorkbench/
- **`php/index.php`**: Muster-style PHP/SQLite multi-user build with sign-in, roles, server-side permission checks, file uploads, an activity log and an email queue. See [`php/README.md`](php/README.md).

## Quick start

1. Open `index.html` in a browser.
2. Pick a demo user (demo mode, no passwords).
3. Click **Load sample RFP + demo data**.
4. Go to **Documents** and click **Upload sample Amendment 0001** to see amendment impact analysis.

**Sample proposals:** Documents (or Help → Training samples) has two fully loaded, fictional federal pursuits for demos and training: *FBS Claims Modernization* (Red Team stage, with an amendment waiting and deliberate gaps to fix) and *OGI SOC & Zero Trust* (Gold Team, nearly final). Each comes with training exercises.

New users are offered a **guided tour** on first sign-in. It walks through the whole workflow in 20 steps and can load the sample RFP and amendment for you. Restart it any time with the **Tour** button. **Help** has a getting-started guide, page guide, gap-detector reference, glossary and troubleshooting. **About** covers version, build and sources.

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
| Exports | Status report, compliance matrix (submission/internal), proposal draft, gap report, amendments, reviews, pricing, Q&A log or full package, each as PDF, Word or Excel |
| Appearance & devices | Light and dark themes (seven each), Light/Dark/System mode; responsive on phones, iPads and laptops |
| Onboarding & support | Guided tour (spotlight, keyboard navigation, one-click sample data), searchable Help, About page |

## Changelog

- **0.6.1:** View button on every export card (and in the matrix export chooser) opens the PDF in an in-app viewer with Download and Open in new tab; offline it shows a print preview.
- **0.6.0:** sample proposal library for demos and training: FBS Claims Modernization (RFP, Red Team stage, one amendment pending) and OGI SOC & Zero Trust (RFQ, Gold Team stage), each with exercises; outline places PWS tasks under the best-matching technical subfactor.
- **0.5.0:** Exports page with ten reports as PDF, Word (.docx) or Excel (.xlsx), Word and Excel generated natively and offline; separate light and dark themes (seven each) with Light/Dark/System mode; responsive layout for iPad portrait and landscape and laptops (slide-out sidebar under 1024px, container-query grids, sticky first column on wide tables, larger touch targets).
- **0.4.1:** source links removed from the app (kept below in this README).
- **0.4.0:** restyled to the NexaBridge AI / Muster design system (Manrope, ink + signal yellow, pill badges, yellow tour spotlight); light/dark/system themes and six palettes; user menu.
- **0.3.0:** guided tour, Help and About pages; gap checks computed once per screen; shared helpers (`qp`, `pageHead`, `APP`).
- **0.2.0:** PHP/SQLite build (Phase 1).
- **0.1.0:** standalone POC.

## Repo layout

| Path | What it is |
| --- | --- |
| `index.html` | Standalone app and single source for the UI and browser logic |
| `php/index.php` | Generated PHP build: deploy this one file; it creates `data/` and `logs/` |
| `tools/server.php` | PHP server source (auth, roles, storage, uploads, mail) |
| `tools/build_php.py` | Rebuilds `php/index.php` from `index.html` + `tools/server.php` |
| `docs/MIGRATION.md` | Target normalized SQLite schema and action list (Phase 2) |

After changing `index.html` or `tools/server.php`, run `python3 tools/build_php.py` and commit both.

## Known limits (POC)

- Extraction and linking use pattern matching and keyword similarity, not an LLM. Review the suggested links.
- Scanned PDFs need OCR first.
- Reading PDF and DOCX uploads and exporting PDF use libraries from cdnjs. Offline, PDF export opens the print dialog instead. Word and Excel exports always work offline.
- In the HTML build, email notifications are queued, not sent. The PHP build can send them with `mail()`.

## Sources that shaped the feature set

- [Deltek — Creating Winning GovCon Proposals](https://info.deltek.com/Creating-Winning-GovCon-Proposals)
- [Deltek — Government Proposal Pricing 101](https://info.deltek.com/Govt-Proposal-Pricing-101)
- [GovEagle — Technical Volume Common Gaps](https://www.goveagle.com/blog/technical-volume-common-gaps)
- [SAS-GPS — What Is a Proposal Compliance Matrix](https://sas-gps.com/blog/proposal-writing-tips/what-is-a-proposal-compliance-matrix/)
- [AcqNotes — Proposal Compliance Matrix](https://acqnotes.com/acqnote/tasks/proposal-compliance-matrix)
- [Contragenix — Proposal Compliance Matrix Explained](https://contragenix.com/proposal-compliance-matrix-explained/)
- [Responsive — Proposal Software](https://www.responsive.io/solutions/proposal-software)
- [ProposalBuild](https://proposalbuild.com/)
