# Form Vault

An IH-owned, reusable WordPress plugin that keeps a copy of every enquiry sent
through a **contact form (Divi, Contact Form 7)** in the WP backend as an
**attributed lead** (UTM / source / landing page / submit page / device), gives
sales a backend list + analytics view, and pushes a GA4 `generate_lead` event.
It can import the history of the abandoned "Divi Contact Form DB" plugin with
one click.

**We do not build the form.** Divi and Contact Form 7 keep owning rendering,
validation, and the notification email. This plugin only records what was
submitted.

Until 1.2.0 the plugin was called "Divi Form Vault". The leads, settings, hooks
and constants keep their old names (`dfv_`), see the comment in `form-vault.php`.

## How it works

| Piece | What it does |
|---|---|
| Capture core | Builder-agnostic pipeline: normalise -> attribute -> spam-check -> store -> announce |
| Divi adapter | Hooks Divi's contact-form submit action, normalises the payload (the ONLY Divi-aware file) |
| Contact Form 7 adapter | Saves an enquiry when the email was sent, and also when it failed; the lead says which. Not for spam, mistakes in the form, or forms with `do_not_store` |
| Form tests | A submission by GuardNgin, or with a field that starts with `IHTEST`: visible as "Test", not counted, no GA4 event, deleted after 30 days |
| Attribution | Front-end cookie keeps first + last touch UTMs, landing page, referrer; attached at capture |
| Spam | Honeypot (JS-injected, Divi only, markup untouched) + heuristics; flags, never blocks |
| Backend | Enquiries (not sent by email, search, detail, "Done", file for Excel), Numbers, Settings with data and privacy tools. The look is the one of GuardNgin: `assets/css/dfv-admin.css` has a copy of its colours, only for `.fv` |
| Not sent by email | Contact Form 7 says it at once. For Divi and old enquiries GuardNgin says it with the functions below. See "What is known about the email" |
| Second copies | "Divi Contact Form DB" saved many enquiries twice. The second row stays in the table with the note `_double` and is not shown or counted. It is deleted together with the first one |
| GA4 | `generate_lead` with the shared IH schema (`lead_source`, `method`, page/form/utm/device) |
| Personal data | WordPress tools "Export Personal Data" and "Erase Personal Data"; leads are deleted after 5 years, or after the time that is set (1 to 10 years, or never) |
| Import | Finds the enquiries of the old "Divi Contact Form DB" and copies them after a click, 200 per page load, never twice; the old data stays untouched |

## Install / first run

1. New website: upload `form-vault-X.zip` from the latest GitHub Release,
   activate. A website that has the plugin in the folder `divi-form-vault`: see
   "Move a website" below.
2. It needs Divi (theme or builder plugin) or Contact Form 7. With neither, the
   plugin loads safely (admin + data available) and says "No supported form
   found".
3. On a site running the old "Divi Contact Form DB": a notice offers to copy its
   enquiries. Nothing starts without a click. The page goes on by itself and says
   at the end "655 of 655". Then it deactivates the old plugin (or tells you to),
   but not when one enquiry could not be copied. Old data is never modified or
   deleted. An enquiry that both plugins saved at the same time is not copied, and
   entries in the trash of the old plugin stay there. Pressing again copies only
   what was never copied: a lead that somebody deleted in Form Vault stays deleted.
   For this the option `dfv_import_copied` keeps the numbers of the copied
   entries, nothing else. Version 1 did not keep them. If its import left
   something out, a lead that was deleted before the update can come back, and the
   text above the button says so. When the database does not answer, the import
   stops, the old plugin stays on, and the button goes on from there. When a
   person asks to be erased, delete the enquiry in the old plugin first.
4. Configure under **Form Vault > Settings** - two tabs: **Settings**
   (attribution, spam, GA4) and **Data & Privacy** (what is stored, export,
   manual delete tools, legacy import, uninstall behaviour). Defaults are
   sane; a new site works out of the box.

## Updates

Installed sites update themselves from GitHub Releases (bundled
`lib/plugin-update-checker`): the Plugins screen shows the update and
auto-updates are on by default - define `DFV_DISABLE_AUTO_UPDATE` as `true` in
`wp-config.php` to opt a site out. Sites on 1.0.0 need one manual upload of a
newer version first.

**One code, two zips.** WordPress switches a plugin off when its main file is
gone after an update. So a website with the old main file must go on getting it:

| Website has | Repository | Zip | Folder and main file |
|---|---|---|---|
| `form-vault.php` (new) | `form-vault` | `form-vault-X.zip` | `form-vault/form-vault.php` |
| `divi-form-vault.php` (from before 2.0.0) | `divi-form-vault` | `divi-form-vault-X.zip` | `divi-form-vault/divi-form-vault.php` |

- **Never rename the repository `divi-form-vault`, and never delete it** as long
  as one website has the old folder. GitHub sends the old address of a renamed
  repository to the new one, and the old websites would take the wrong zip.
- **One zip per Release.** 1.2.0 takes the first zip of a Release, whatever its
  name is.
- **The tag in `divi-form-vault` is not the commit of the source code.** When
  GitHub does not answer the question for the latest Release, 1.2.0 installs the
  source archive of the latest tag. So `bin/build-release.sh` makes a commit with
  exactly the files of the old zip, on no branch, and only that commit gets the
  tag there. **Never push another version tag to `divi-form-vault` by hand.**
  2.0.0 and newer take only our zip from the latest Release, else nothing.

To ship a version: bump `Version:` + `DFV_VERSION` + `Stable tag` (all three
must match), add the changelog entry to `readme.txt`, commit, run
`php tests/run.php`, then `bin/build-release.sh --publish` - it builds both
zips, pushes the branch and the tag `vX.Y.Z` to `form-vault`, pushes only the tag to
`divi-form-vault`, and creates one Release in each repository. Every site picks
it up within ~12 hours. When it stops half-way, run it again on the same commit: it
goes on where it stopped. It stops before it changes anything when the tag `vX.Y.Z`
here is not the last commit, or when a Release that is there has other files.

  `--publish` needs the private key of GuardNgin in `GUARDNGIN_SIGNING_KEY`. It
  puts the signature `<zip>.sig` on the Release in `form-vault` only: GuardNgin
  installs Form Vault by itself, and only a signed zip.

## Move a website to the new folder

A website with the old folder updates itself to 2.0.0 in that folder and works
on. Moving is not urgent. When you do it, keep this order:

1. Make a backup of the database.
2. **Update the old folder to 2.0.0 or newer first** (Plugins screen), before the
   new one is on the website.
3. Upload `form-vault-X.zip` and activate it. wp-admin now says that the plugin
   is there twice, with the steps below. The old one still does the work.
4. Switch off the one in the folder `divi-form-vault`. The new one takes over
   with the same leads and settings.
5. Look at the list of enquiries and send one form with `IHTEST`.
6. Delete the one in the folder `divi-form-vault`, while the new one is switched
   on. WordPress asks if you want to delete the plugin "and its data": the leads
   stay, because the new one is there.

**Why the update comes first:** 2.0.0 keeps the leads whenever another copy or
the folder `form-vault` is there. 1.2.0 does not know about another copy. When
"Delete all data on uninstall" is on, and 1.2.0 is deleted while no 2.0.0 is
switched on, 1.2.0 deletes all leads. Nothing in 2.0.0 can stop that.

## Tests

`php tests/run.php` - plain PHP with stand-ins for WordPress and a table in
SQLite, no server. One part: `php tests/run.php cf7`. The part `zips` builds the
last COMMIT, so commit first.

## Per-client reuse

Nothing client-specific lives in code - deploy the same plugin to any site.
GA4: if the site runs GTM, events ride the existing dataLayer; else set a
Measurement ID under Settings. The event for Contact Form 7 has its own switch:
on for a new site, OFF on a site that updated from 1.2.0, because it may count
these forms itself already. PDPA stance: export/delete tools under Settings >
Data & Privacy.

**How long leads are kept:** 5 years, unless the client chooses 1 to 10 years or
"Keep until I delete them" under Settings > Data & Privacy. The daily clean-up
deletes at most 500 rows a day, leads and form tests together, and writes one line
with the date and the numbers, shown on the same tab. Before the first deletion a
notice in wp-admin says for 30 days how many leads will go and when. These 30 days
start on the first page load with 2.0.0, when a person chooses a shorter time,
when old leads appear (an import, a table from a backup), and when the clean-up
did not run for more than 30 days (an old backup of the database, the plugin was
switched off). That last reason never counts twice without a deletion in between:
WordPress runs the clean-up only when somebody visits the website, and the old
leads of a website with few visitors must go too. A longer time needs no wait.
Form Vault stores no uploaded files, only their names, so there are no files to
delete with a lead.

A backup of the database also brings back the settings of its day, and one that was
made during a wait may bring no new wait: look at "Keep enquiries for" right after you put
a backup back, because a later choice, for example "Keep until I delete them", is lost.

## Verification status (first site: 2026-07-28)

The two launch gates are RESOLVED:

1. **The Divi submit hook** - `et_pb_contact_form_submit` (3 args,
   `field_id => {label, value}`) confirmed against a reference implementation
   declaring Divi 4 + Divi 5 compatibility. The adapter stays shape-tolerant.
2. **The old plugin's storage** - both known variants mapped and the premium
   one verified END-TO-END on a live site (3 submissions migrated clean, old
   plugin retired): wp.org "Contact Form DB Divi" (`lwp_form_submission`) and
   the premium "Divi Contact Form DB" (`divi_cf_db`, single `sb_divi_cfd`
   wrapper meta with nested slashed-JSON). Unknown variants fall back to an
   adaptive mapper + on-screen skip diagnostics; a custom source can be
   pinned via the `dfv_legacy_source` filter.

Also proven on the first site: the table-creation self-heal (see
QA-CHECKLIST.md for the full deploy matrix and the remaining per-site checks:
first live submission, GA4 DebugView, spam paths).

## Hooks for developers

| Hook | Type | Purpose |
|---|---|---|
| `dfv_capture_submission` | filter | Mutate the normalised submission before storage |
| `dfv_capture_attribution` | filter | Supply attribution columns (+ `_extra_fields`) |
| `dfv_capture_is_spam` | filter | Spam verdict for a row |
| `dfv_submission_captured` | action | After insert of a lead or spam: `($id, $row)` |
| `dfv_test_captured` | action | After insert of a form test: `($id, $row)` |
| `dfv_ga4_params` | filter | Adjust the `generate_lead` params |
| `dfv_legacy_source` | filter | Pin the legacy import source descriptor |
| `dfv_client_ip` | filter | Correct the client IP behind a proxy/CDN |
| `dfv_spam_heuristics_verdict` | filter | Add site-specific spam heuristics |

## Functions for other plugins

Use them with `function_exists()`, on the hook `init` or later. They only read,
except `form_vault_import_step()` and the three `form_vault_mark_...()`.

- `form_vault_status()` - version, `sources` (`divi`, `cf7`), `healthy`,
  `saves_since`, `leads_30_days`, `last_lead`, `oldest_lead`, and `unsent` with
  `open` (not sent by email, or maybe not, and not "Done"), `first` and `last`
  (Unix time of the first and the last of them, 0 = none). Numbers and times only,
  nothing about a person.
- `form_vault_has_test( $form_id, $since )` - did a test of this form arrive
  since this Unix time?
- `form_vault_import_status()` - how far the import from "Divi Contact Form DB"
  is: `found`, `readable`, `running`, `done`, `complete`, `moved`, `left`.
- `form_vault_import_step()` - copies the next piece and gives the same, with
  `ok`. The caller checks the rights and the nonce, and switches the old plugin
  off, only when `complete` is true.
- `form_vault_mark_unsent( $times, $id = 0 )` - the email of the leads that were
  saved in these seconds (Unix time), or of the one with this number, did not go
  out. Returns how many, each enquiry once.
- `form_vault_mark_sent( $times, $id = 0 )` - the same for "it went out".
- `form_vault_mark_checked( $from, $to )` - all records of the emails between
  these times were read, and every failed one is marked. A lead of this time
  without a mark is then "No failure found". Call it after the marks.

The action `form_vault_import_complete` runs each time the import comes to its
end, also when nothing was new. When it brought new leads, the checked periods
are forgotten, because these leads were never compared: check again from the
beginning. So after this action, look at `unsent` and the periods again.

## Inside another plugin

A plugin that has Form Vault inside writes its own plugin file (`name/name.php`)
in the option `form_vault_home`. As long as that file is there, deleting the
single plugin Form Vault never deletes the leads, also with "Delete all data on
uninstall" on and also while the other plugin is switched off.

## What is known about the email

In the table, `is_spam` is 0 for a lead, 1 for spam and 2 for a form test. What
Form Vault notes itself is in the column `fields`, in names with `_` in front. A
visitor cannot write such a name.

- `_mail`: `sent`, `failed`, `unknown` (PHP stopped while sending) or `stopped`
  (another plugin stopped it). For Contact Form 7 it is written when the form is
  sent, and no other plugin changes it. For the others a failure wins over "sent".
- `_done`: Unix time when somebody pressed "Done".
- `_double`: number of the row that this one is the second copy of. Two rows are
  copies when both come from the old plugin, all texts are the same, and they are
  not more than 2 seconds apart. Two people in one second stay two enquiries.

The order: failed, sent, checked period, nothing. "Not checked yet" is shown as
long as nothing is known: never say "all fine" about something nobody looked at.

## Adding another builder (adapter guide)

Implement `DFV_Source_Interface` (see `includes/capture/interface-dfv-source.php`
for the contract + the generic submission shape), hook your builder's submit
event, normalise, call `DFV_Capture::capture()`. Add it to
`DFV_Plugin::sources()` and `DFV_Plugin::boot()` behind your builder's presence check. The core (attribution,
spam, storage, backend, GA4) needs no change - if it does, fix the core.

## House rules

English only, no em-dashes, GPL-2.0-or-later, prefix `dfv_`, text domain
`form-vault`. Never `git add -A`. Build/test on staging or behind a fresh
backup - never on a live client site.
