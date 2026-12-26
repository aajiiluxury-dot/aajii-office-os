# Changelog

## 2.4.7
- One-time: every lead that came in before 26 Dec 2026 4:35 pm and was still "New" moves to "Contacted". Old leads never called are marked as old leads, so they no longer count as missed calls (dashboard, Leads page, daily email) or in the 5-minute call rate. Lead counts are unchanged.

## 2.4.6
- Ads: data sent from Make now marks Meta as connected (shows "Updated …" instead of "Not connected yet").

## 2.4.5
- Lead sheet script now sends new leads every 1 minute (was 5) so sales can call faster.

## 2.4.4
- Make.com: also accepts Facebook Insights Get Insights rows (campaign rows and daily rows) sent through Array aggregator + Transform to JSON.

## 2.4.3
- Meta numbers can also arrive from Make.com (no Meta developer account needed): account + campaigns + daily, posted to the ads webhook link (Ads connections → Copy Make / webhook link).

## 2.4.2
- Ads connections also at the bottom of the Ads page (founder and admin).

## 2.4.1
- Meta: several ad accounts per brand (comma separated); numbers are added together, campaigns listed from all.

## 2.4.0 — automatic ads data
- Meta (Facebook/Instagram): connect once with a System User token + ad account IDs (Admin → Ads connections); numbers update every 3 hours and on Refresh now.
- Google Ads: copy-paste script per brand (Google Ads → Scripts, hourly) sends spend, clicks, conversions, daily numbers and campaigns.
- New Ads page: platform tabs; spend, reach, views, clicks, CTR, cost per click, platform leads, cost per lead, Office OS leads, meetings/won, cost per meeting; 30-day spend/leads chart; campaign table with status.
- Founder home Ads card/panel now uses the automatic spend. ChatGPT spend stays manual for now.
- Token is kept only on the server, never sent to the app. Sales cannot see ad data.

## 2.3.1
- My tasks: ✓ marks your own task done in one tap; 🗑 deletes a task (one confirmation).
- Delete task: the person who created it, admins and heads. Own tasks need no proof to finish; tasks from others still need proof.

## 2.3.0 — upload files
- Files → Add file: Upload from computer / phone (pick several or drag and drop, with progress) or Paste a link.
- Uploaded files are private: stored in a locked folder, opened only through the Office OS by logged-in team members (logged-out = login page).
- Allowed: PDF, photos, Word/Excel/PowerPoint, CSV, DWG/DXF/SKP, ZIP/RAR/7z, MP4/MOV, audio. Deleting the entry deletes the file.

## 2.2.3
- Sales can delete leads too (everyone who sees Leads).

## 2.2.2
- Delete lead: trash button on each lead row and Delete lead inside the lead, one confirmation. Founder, admin and Marketing only (blocked on the server for others). Logged in Activity log.

## 2.2.1
- My tasks on everyone's home page (founder too), with quick Add a task for myself + optional due date. Tasks given by others also show there.

## 2.2.0 — Ads
- Founder home: Money in replaced by Ads this month (leads per platform + spend). New Ads panel: Meta, Google, ChatGPT — leads, meetings+, won, spend, cost per lead.
- New Ads page (founder + marketing): this month and last 3 months. Marketing types monthly spend per platform and brand (Update spend).
- New lead source "ChatGPT ad" (auto-detected from campaign/form names containing ChatGPT/OpenAI).

## 2.1.0 — founder home, important-only log
- New founder home: Leads this month, Called in 5 min, Won this month, Money in/out, Payments due, Team today; Needs you (approvals, missed leads, late projects, dues, stuck/short material, outside check-ins, overdue tasks); Sales pipeline; Projects by stage; Team today.
- Live activity removed from the home page (all roles). Activity log (menu) shows important actions only.
- Routine actions are no longer logged: normal check-in/out, logins, password changes, calls, plans, reports, task done, lead stage moves, tags, auto lead assignment, files, schedule, site updates, stock moves.

## 2.0.2 — founder login
- My settings → Founder login: the founder makes a separate Office OS login (WhatsApp number or email + own password) that cannot open WordPress admin. The website admin account still opens the OS as founder.
- Nobody except the founder can reset the founder login (Office OS admins are blocked).

## 2.0.1
- Undo check-in / Undo check-out on the Attendance page (same day) for mistakes; then check in/out again. Every undo is in the Activity log; undone check-outs show "Corrected" to heads.

## 2.0.0 — Admin role
- New Office OS admin (default: Indrajeet). Admins get the Admin page (staff, rules, holidays, company details, leads setup, who sees what, GPS), Members, and every section.
- Founder keeps the business view: Today, Approvals (decides), Leads, Projects, Tasks, Dispatch, Stock, Accounts, Attendance, Reports, Activity log, Team.
- Admins can never reset the website owner login. Safety net: wp-admin → Settings → Office OS → Office OS admins.

## 1.9.0 — GPS attendance
- Check in / check out takes the phone location (only at that moment). Inside 150 m of the office = normal check-in.
- Outside (or location off): staff pick a reason (At site + which site, Client meeting, Factory, Market, Other); entry waits for approval.
- Attendance page: Location column with distance + map link; heads get Outside check-ins to approve (Approve / Reject).
- Rejected days count as absent in scorecards.
- Settings → Attendance GPS: set office location by standing in the office, or paste from Google Maps; radius (default 150 m).

## 1.8.2 — email login
- Staff can log in with their WhatsApp number or the email on their profile. Login box says "WhatsApp number or Email" (no more "Username").
- Staff email is copied to their login (once for existing staff, and on every save/approval) so "Lost your password?" emails them a reset link.

## 1.8.1
- Fix: people approved through the join link could not get a new password from Edit (form looked for the wrong login field).

## 1.8.0 — staff join link + approval
- New invite link (Members page): staff pick their name, add WhatsApp number, set a password, fill designation, email, DOB, address, emergency contact.
- Requests wait in Members → Waiting for approval; Approve saves the details and turns on the login; Reject removes it.
- Waiting people can't log in ("Waiting for approval" message).
- Members page for the founder and member managers (default Indrajeet): invite link, approvals, team logins, Edit / set new password.
- Member managers can edit staff and set passwords, but never the founder or other settings.
- Passwords are stored hashed only (nobody can read them); a forgotten password is replaced via Edit.

## 1.7.1
- Name corrected to Indrajeet Thakur (updates the live staff record automatically, once).

## 1.7.0 — lead assignment rules
- Only the founder and Marketing can reassign leads (owner box, bulk Assign). Blocked on the server too.
- Sales (Jubishree, Ricky) see all leads and the Owner column, but cannot move leads.
- Hot & Warm leads go mostly to one person (default Jubishree, 3 of every 4); the rest go to the other Sales staff.
  Applies when a lead arrives tagged Hot/Warm or when anyone tags it Hot/Warm (once per lead). Settings → Leads.

## 1.6.3
- Team page on phones is now a compact list: small photo circle, name, designation, number, round Call / WhatsApp buttons (about 3x shorter).

## 1.6.2 — cleaner soft look
- Lighter, emerald-tinted shadows instead of grey; soft gradient cards and background glow.
- Coloured top strip on number cards (green ok, red alert), gold gradient buttons, glowing gold active menu item.
- Team cards lift on hover, gold ring on initials; frosted bottom tabs on phone; better spacing between blocks.

## 1.6.1
- Franchise section hidden for now (for everyone, including founder).

## 1.6.0 — soft (neumorphic) look, Team page, who sees what
- New soft "neumorphism" look: raised cards and buttons, pressed-in fields, emerald rail with gold active item.
- New **Team** page for everyone: photo initials, designation, department, brands, number with Call / WhatsApp, email.
- Staff form gets Designation and Email.
- **Leads only for Sales & Marketing** (and founder). Blocked on the server too, so others can't load lead data.
- Settings → **Who sees what**: tick which roles can open each section. Sensible defaults per role.
- Lead numbers removed from the Today page for people who can't see leads.

## 1.5.0 — phone layout
- Emerald header with logo, page title and a brand switch button.
- Bottom tab bar (Today, Leads, Tasks, Attendance + More) chosen by role, with red counts.
- "More" sheet with every section, brand switch and Log out.
- Tables turn into cards on phones; forms open as bottom sheets with Save always visible.
- Bigger touch targets; no zoom-in when typing on iPhone.

## 1.4.2
- Settings → Leads from Meta / Google ads: "New ad leads go to" (share or all to one person) and "Who sees which leads" (sales & marketing see all, default).
- Leads page (founder / heads): "Assign these N to…" moves all leads currently shown to one person.

## 1.4.1
- Lead sheet script: new OWNER setting to give all leads of one sheet to one person.
- "Latest update" shows only calls logged by the team (not ad set names).
- Ad set name kept with the campaign details; G+1 / G+2 written neatly.
- Sales staff see "· your leads" next to the count.

## 1.4.0
- New Leads / CRM pipeline like the GharBanow sheet dashboard: KPI cards (total by platform, new, hot/warm/cold, follow-ups due), search and filters, table with source, project & budget, city, tag, stage, next step with Advance, latest update; "All stages" board view; phone-friendly cards.
- Lead import reads project type, budget, start time, meeting mode, platform, tag, stage and received time from Meta / Google sheets. Older leads come in as imported (no false "missed" timers).
- Office OS → Settings now has "Leads from Meta / Google ads" with the ready script for the AAJII or GHARBANOW sheet.
- New lead form has project, budget, start time and tag.

## 1.3.2
- First update delivered through GitHub ("Update now" on the Plugins page). No feature changes.

## 1.3.1
- Updates are read from this repository's main branch (no release step needed).

## 1.3.0
- One-click updates, safety copy of all data before every update.
