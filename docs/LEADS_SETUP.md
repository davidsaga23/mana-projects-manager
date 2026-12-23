# Commercial leads: Apollo, Claude grading and the leads sheet — setup

What this adds to the Commercial tab (David, 2026-12-22):

1. **Import an Apollo export.** Use Import on Prospects as usual. Apollo's columns are recognised
   by themselves: company size, funding, LinkedIn, phones, seniority and so on. Each company lands
   in Prospects as **Contacted**. Re-importing a fresh export **fills blank fields** on people
   already saved and never overwrites what you typed.
2. **The leads Google Sheet stays in step**, both ways. Edits in the sheet reach Commercial, and
   edits in Commercial reach the sheet. If the same cell changed on both sides between two syncs,
   **the sheet wins** and Anima writes its old value in the lead's activity.
3. **Grade with Claude.** Claude searches the web for each selected company (what it is making,
   funding, marketing, hiring, Apollo's buying intent) and grades it A–D: A approach now, B worth a
   try, C long shot, D not a fit. Each grade comes with reasons, sources and openers for a first
   message. **Nothing is ever sent to a prospect:** Anima only researches.
4. **Fill from Apollo.** Fills missing emails, phones and LinkedIn for the selected people.
   Mobile numbers are optional: tick "incl. mobiles", which costs more Apollo credits.
5. **Check jobs.** Asks Apollo whether each person still works at the company. If they have moved,
   a "Moved → New company" badge shows, with **Add there**: that adds them as a contact at the new
   company (a new Prospect if needed) and fills their new email.

6. **Find leads** (a second way in, beside the CSV import, which stays). Describe the people you
   want ("marketing directors at AAA studios, 200 to 5,000 people, US and UK"). Claude suggests
   Apollo filters, which you can change or type yourself. **Search Apollo** lists who matches; the
   search uses no credits, but Apollo hides surnames ("Mo***s") and emails until a person is filled.
   Tick people and **Add to Prospects**. With "Fill names & emails from Apollo" ticked (about 1
   credit each), their real name, email, LinkedIn and company details arrive within minutes, and
   the next sync adds them to the GAMES tab. Needs the Apollo key; Claude is optional.
   Filters: company **industry** (video game companies are Apollo's "Computer games"), job titles,
   seniority, company size and revenue, locations, **email status** (Verified by default), titles to
   leave out, and **company keywords** for a niche (about 2 Apollo credits a search). Buying intent
   is not in Apollo's API: filter by intent in Apollo and use Import CSV. **More filters** has the
   rest of Apollo's people search: companies hiring for a title (where, how many jobs, how
   recently), headcount growth, lookalike companies, technologies used, and people, locations, past
   titles and websites to leave out, plus NAICS/SIC codes. Companies already in Commercial are left
   out by default.

The slow work (Claude, Apollo) runs in the background, never in the page. Prospects shows a
"Grading… / Filling…" badge and updates by itself when the work is done.

## One-time setup (David, on the server)

1. **Database update.** Open Migrations (`migrate.php`) and apply **118_crm_lead_research**.
   Until then Commercial works exactly as before.
2. **Make the leads file a real Google Sheet.** The current link is an uploaded Excel file, which
   Google's API cannot edit. Open it, choose **File → Save as Google Sheets**, and use the new
   sheet's link from now on.
3. **Share that sheet** with the service account the Spell backup already uses (its email is on
   the Sheet backup page, ending in `iam.gserviceaccount.com`), as an **Editor**.
4. **config.php** on the server (see `config.example.php` for the comments):

   ```php
   'crm_leads_sheet' => 'https://docs.google.com/spreadsheets/d/…/edit#gid=…',  // the GAMES tab's link
   'apollo_api_key' => '…',          // apollo.io → Settings → Integrations → API
   'crm_ai_monthly_usd' => 40,       // Claude spend cap per month
   'apollo_monthly_credits' => 300,  // Apollo credit cap per month
   ```

   Claude uses the `anthropic_api_key` Anima already has. Keys go only in config.php, never in
   chat, email or git.

   **The Apollo key's APIs** (Apollo → API keys → the key → APIs). Tick exactly these; leave the
   rest off, above all sequences, emails, contacts, accounts and deals (they create or send):
   - `api/v1/mixed_people/api_search`: Find leads (free)
   - `api/v1/mixed_companies/search`: Find leads' company keywords (1 credit a page)
   - `api/v1/organizations/enrich`: Find leads' lookalike companies (1 credit a company not in Commercial)
   - `api/v1/people/match`: Fill from Apollo, Check jobs
   - `api/v1/people/phone_enrichment_status` and `api/v1/webhook_result/show`: mobile numbers
5. **cPanel → Cron Jobs**, every 2 minutes:

   ```
   */2 * * * *   /usr/local/bin/php /home/ACCOUNT/public_html/cron_crm.php >/dev/null 2>&1
   ```

   It works through the queue and syncs the sheet every 10 minutes. "Sync now" in Commercial
   syncs at once, and so does every import.
6. **Apollo intent topics.** Apollo exports buying intent only once intent topics are set up in
   Apollo (Settings → Intent). Until then the intent columns are empty and Claude says so.

## How the sheet sync behaves

- **One row per person**, like Apollo's export. Company columns repeat on each row of the company.
- **Rows are matched by the "Anima ID" column**, which the sync adds. Sorting, filtering and
  inserting rows are safe. Don't type in that column, and don't copy a row with its id.
- **Columns are matched by heading.** Apollo's wording (Company Name, Email, # Employees…) and the
  GAMES tab's own (Company, Name, Position, Contact Linkedin, Contact Email, Type of games, Company
  website, Company main phone, Email status (Apollo), Employees / Annual revenue (Apollo est.), City,
  Country) both work. The sync adds what it needs (Phone, Anima ID, Anima Status, Anima Grade, Anima
  Grade Reason, Anima Job Check). After database update 120 it also syncs, both ways, Priority (H),
  Outreach status (I), Contacted through (J), Date of First Lead (K), Date Last Contacted (L), Other
  Notes (M) and Contacted by (N): each person's own values, editable in Prospects. Other columns
  (2nd Cntct by, CLAUDE NOTES, In current role since, What the company does) stay the sheet's own.
  Dates are kept exactly as typed in the sheet.
- **A row with only a company** (no name, no email) becomes a Prospect with no contacts. Its Anima ID
  is `L` and a number. When a name is typed into that row later, the person becomes its first contact.
- **A new row typed into the sheet** becomes a Prospect, or a contact on the company already in
  Commercial, and gets its Anima ID.
- **Deleting a row in the sheet does not delete anything in Commercial.** The sync reports it and
  does not add the row back. Delete in Commercial if the lead should go.
- **Anima Status** can be changed in the sheet, to one of Commercial's statuses. Anything else is
  put back. The Anima Grade columns are Anima's: edits there are overwritten.
- Values are written as plain text, never as formulas.

## Costs

- **Claude:** roughly $0.20–$0.80 a company (Claude Opus 5.6 with up to 8 web searches at $0.01
  each). Capped by `crm_ai_monthly_usd`.
- **Apollo:** about 1 credit a person for Fill or Check jobs, about 8 more for a mobile number.
  Capped by `apollo_monthly_credits`.
- At a cap, the rest of the queue waits until next month, or until the cap is raised.
- Commercial shows this month's spend against both caps.

Claude Opus 5.6 requires the Anthropic account to keep the standard 30-day data retention. If the
organisation is on zero data retention, change `CRM_AI_MODEL` in `includes/crm_research.php` to
`claude-opus-5-5`. If Claude declines a request, it is retried once on a fallback model
(`fallbacks: "default"`).

## Please check

`CRM_MANA_BRIEF` in `includes/crm_research.php` describes Mana to Claude, to judge fit. Claude
wrote it from what Anima knows. Correct it (services, typical budgets, ideal clients) and the
grades get better.

## Files

`migrations/118_crm_lead_research.sql` · `includes/crm_facts.php` (Apollo's columns) ·
`includes/crm_sheet.php` (the sync) · `includes/crm_research.php` (Claude) · `includes/apollo.php` ·
`includes/crm_jobs.php` (the queue) · `cron_crm.php` · `commercial_api.php`, `assets/commercial.js`,
`assets/commercial.css`.
