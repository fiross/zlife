---
title: 'Z-Life AI: An Open-Source Longitudinal Care Tracker and Home–School Coordination Platform for Neurodivergent Youth'
tags:
  - autism
  - ADHD
  - sensory processing
  - ecological momentary assessment
  - assistive technology
  - digital health
  - React
  - PHP
  - large language models
authors:
  - name: Firos Shamsudeen
    orcid: 0000-0000-0000-0000 # TODO: replace with your actual ORCID before submission
    corresponding: true
    affiliation: 1
affiliations:
  - name: Independent Researcher, United States # TODO: update institution/location as appropriate
    index: 1
date: 21 December 2026
bibliography: paper.bib
---

# Summary

`Z-Life AI` is an open-source, mobile-first web application designed to support structured longitudinal care logging, home–school coordination, and qualitative pattern synthesis for neurodivergent youth—particularly adolescents on the autism spectrum with co-occurring attention-deficit/hyperactivity disorder (ADHD) and sensory processing differences. Built with a React 19 single-page frontend, a lightweight PHP REST API, and dual-mode MySQL/SQLite persistence, the software runs reliably on low-cost shared web hosting or zero-configuration local environments. Caregivers capture ten daily domains—including sleep duration, mood state, dynamic medications, menstrual cycle and flow intensity, sensory behaviors, calming interventions, therapeutic activities, exercise, nutrition, and narrative observations—through a low-friction numeric keypad interface. Role-based access separates full parental data entry and configuration from read-only teacher summaries equipped with a rapid, one-tap Sensory SOS de-escalation guide. An optional, fault-tolerant forecasting module synthesizes 30-day behavioral logs alongside an individual's diagnostic summary and active clinical challenges via the Google Gemini API—gracefully falling back to a deterministic rule-based heuristic when offline or rate-limited—while RFC 4180 CSV export enables straightforward sharing with clinicians, occupational therapists, and researchers.

# Statement of need

Families and educators supporting autistic and ADHD adolescents face persistent difficulty capturing multi-domain behavioral antecedents in real time. Sensory modulation differences affect a large majority of autistic individuals [@bensasson2009; @robertson2017], and emotion dysregulation frequently mediates the pathway between sensory processing distress and challenging behavior [@sung2024]. Sleep disturbances independently exacerbate daytime behavioral and regulatory difficulties [@mazurek2016], while cyclical hormonal changes during menstruation can substantially amplify sensory sensitivity and distress in post-menarcheal autistic youth [@steward2018; @ellis2025].

Conventional paper diaries and ad-hoc messaging between home and school suffer from missingness, recall bias, fragmented formats, and poor longitudinal retrievability. Conversely, many clinical research platforms require paid cloud subscriptions, complex institutional infrastructure, or heavy user onboarding that depresses daily caregiver adherence. Ecological momentary assessment (EMA) research in autism highlights the value of brief, contextually embedded daily tracking [@chen2025], particularly for understanding caregiver-facilitated emotion regulation [@rovane2025], yet accessible open-source software tailored simultaneously to family routines, classroom staff, and structured clinician export remains scarce.

`Z-Life AI` addresses this gap for caregivers, special education teams, occupational therapists, and single-case or observational autism researchers who need an immediately deployable, privacy-preserving, self-hosted longitudinal instrument. By keeping routine capture under a minute on mobile devices, synchronizing morning sleep and medication context for teachers, and exporting standardized UTF-8 CSV tables ready for statistical software, the platform lowers operational barriers to sustained real-world data collection.

# State of the field

Existing tools relevant to neurodivergent care tracking fall into three broad categories: (1) commercial autism/ADHD parenting and behavior-tracking apps, (2) school-based Daily Behavior Report Cards (DBRCs) and special education data sheets, and (3) general-purpose research EMA platforms.

Scoping reviews of mobile health (mHealth) apps for parents of children with autism note that most offerings are proprietary, focus narrowly on early-intervention training rather than ongoing adolescent sensory and physiological tracking, and rarely provide transparent data export or self-hosting [@bharat2023]. Electronic DBRCs have demonstrated efficacy as home–school bridging tools for reducing disruptive behavior and improving classroom functioning in youth with ADHD [@iznardo2020], but they typically emphasize school compliance metrics rather than integrated sensory diets, medication adherence, sleep duration, or menstrual-sensory co-tracking. General-purpose research EMA platforms (e.g., REDCap-based survey workflows or commercial telemetry apps) provide strong psychometric tooling, yet generally lack dual-role caregiver/teacher operational UX, embedded emergency calming protocols, and turnkey deployment on commodity shared hosting without dedicated IT administration.

*Build vs. contribute justification:* Extending an existing commercial app was infeasible due to closed source code, subscription barriers, and third-party data stewardship over sensitive pediatric health records. Adapting a school-only DBRC or generic survey builder would require rewriting core domain primitives—specifically schema-less extensible checklists that preserve historical records, timezone-safe local date logging, role-segregated read-only teacher views with an immediate Sensory SOS modal, and an optional scope-isolated LLM synthesis layer with deterministic fallback. `Z-Life AI` therefore fills a distinct open-source niche combining low-cost self-hostability, caregiver-centered ergonomics, and structured longitudinal data export.

# Software design

`Z-Life AI` is organized around four deliberate architectural trade-offs optimized for reliability, privacy, accessibility, and zero-ops deployment:

1. **Commodity-hostable stack with zero-config local fallback.** Rather than requiring Docker orchestration, managed serverless databases, or persistent Node.js runtimes, the production build serves static React 19/Vite/Tailwind CSS assets backed by stateless PHP PDO endpoints (`api/`) and a single relational database. In `config.php`, the connection layer attempts MySQL/MariaDB first and automatically falls back to a local SQLite database (`tracker_local.sqlite`), enabling immediate local evaluation and reproducible classroom or research piloting with no external database setup. Non-destructive self-healing migrations inspect existing columns (`SHOW COLUMNS` in MySQL, `PRAGMA table_info` in SQLite) to evolve schema fields—such as menstrual cycle tracking—without data loss.
2. **Extensible JSON-column domain modeling with soft-deleted master lists.** Clinical regimens change frequently as medications, sensory tools, and activities are trialed or discontinued. Instead of rigid join tables requiring schema migrations per intervention, `z_logs` stores one row per calendar date with JSON arrays (`medications_json`, `sensory_behavior_json`, `interventions_json`, `activities_json`, `food_json`) paired with a `master_lists` configuration table. Disabling an item sets `is_active = 0`, removing it from future daily forms while keeping all historical logs intact for longitudinal integrity.
3. **Lightweight, privacy-first role separation and isolated demo mode.** Authentication (`api/auth.php`) uses a tactile 3×4 numeric keypad backed by PHP sessions and `password_hash`/`password_verify` (bcrypt) credentials stored in `users`. Three distinct access contexts protect sensitive records: `parent` (full read/write, master configuration, history browsing, CSV export), `teacher` (read-only daily briefing, discreet cycle-awareness banner, and a four-step `SensorySOSModal` covering noise dampening, deep pressure and neutral warmth, visual stimuli reduction, and oral sensory input), and a fixed isolated `demo` session (`1234`) that serves synthetic sample entries with writes disabled and zero queries to real logs. Client-side date logic (`src/utils/date.js`) constructs local `YYYY-MM-DD` strings and anchors date shifts at noon to eliminate UTC-boundary and Daylight Saving Time rollover errors common in late-evening logging.
4. **Fault-tolerant, optional AI synthesis and non-authoritative framing.** Longitudinal forecasting (`api/get_app_forecast.php`) combines up to 30 recent log entries with `active_challenges` and `diagnostic_summary` from `master_settings`, querying Google's Gemini `generateContent` endpoint [@gemini2025] using a configurable model cascade (`GEMINI_MODEL` environment override with ordered fallback candidates) and strict JSON output formatting (`current_analysis` and a three-day `mood_forecast`). Responses are cached per session scope for 10 minutes with explicit guards preventing demo-mode text from leaking into authenticated sessions. Crucially, the AI layer is designed strictly as an optional assistive synthesis aid rather than a diagnostic engine: if no API key is configured, quotas are exhausted, or network access fails, the endpoint falls back cleanly to a deterministic rule-based heuristic synthesizer tagged via the `X-Forecast-Source` response header. Automated cron jobs (`cron/daily_forecast_cron.php`, `cron/daily_reminder.php`) extend this workflow with token-protected daily SMTP briefings and missing-log reminders.

To preserve full researcher ownership and interoperability, `src/utils/exportCsv.js` and `api/logs.php?export=csv` generate RFC 4180 CSV exports prefixed with a UTF-8 byte order mark (BOM) so Unicode status labels and narrative notes open cleanly in spreadsheet and statistical tools.

# Research impact statement

`Z-Life AI` originates from real-world, sustained family caregiving practice for a neurodivergent adolescent and provides an openly inspectable reference architecture for translational digital-health and special-education software. Its near-term scholarly utility spans three areas: (1) serving as an adaptable, zero-cost data-collection instrument for single-case experimental designs (SCEDs), N-of-1 trials, and feasibility studies examining relationships among sleep, menstrual cycle phase, medication timing, sensory antecedents, and calming interventions; (2) providing an open benchmark blueprint for integrating optional, fallback-safe LLM summarization into caregiver-facing health applications without sacrificing data sovereignty; and (3) supporting reproducible teaching and piloting via its built-in SQLite fallback, isolated demo mode, and standardized CSV export schema.

Because the repository currently documents a single-family deployment transitioning into open-source community release, formal multi-site clinical validation, external user adoption metrics, and empirical evaluation of forecasting accuracy against clinician ratings have not yet been conducted and remain important directions for future collaborative study.

# AI usage disclosure

Generative AI tools were used transparently across software development, documentation, and manuscript preparation for this submission:

- **Software creation and development:** Large language model (LLM) coding assistants (including Google Gemini-powered agentic tooling) were used to assist in scaffolding and iterating on React components, PHP API endpoints, CSS styling, and deployment/cron scripts, including the prompt-structuring logic in `api/get_app_forecast.php` and `cron/daily_forecast_cron.php`. At runtime, `Z-Life AI` optionally invokes the Google Gemini API solely for longitudinal text synthesis of user-entered tracking logs, with a non-AI deterministic fallback implemented in PHP.
- **Documentation writing:** AI assistance was used to help draft and organize portions of `README.md` and inline code comments.
- **Paper authoring:** An AI assistant (Gemini) was used to draft the initial structure and prose of `paper.md` and format verified bibliographic entries in `paper.bib` based on inspection of the repository source files and peer-reviewed literature lookups.

**Human verification:** All architectural decisions, domain tracking definitions, clinical workflow requirements, and real-world usability refinements originate from the author's caregiving experience and direct testing of the deployed application. Before submission, the author is responsible for reviewing, verifying, and editing all code, security configurations, bibliographic citations, and manuscript claims for accuracy, completeness, and ethical compliance.

# Acknowledgements

The author thanks Zeba, family members, and educators whose daily routines, observations, and sensory-support feedback shaped the design requirements of `Z-Life AI`.

# References
