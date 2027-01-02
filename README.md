# Form Vault

An IH-owned, reusable WordPress plugin that keeps a copy of every enquiry sent
through a **contact form (Divi, Contact Form 7)** in the WP backend as an
**attributed lead** (UTM / source / landing page / submit page / device), gives
sales a backend list + analytics view, and pushes a GA4 `generate_lead` event.
It can import the history of the old plugins "Divi Contact Form DB" and
"Advanced CF7 DB" with one click.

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
| Import | Finds the enquiries of the old "Divi Contact Form DB" and "Advanced CF7 DB" and copies them after a click, 200 per page load, never twice; the old data stays untouched. See "Import from Advanced CF7 DB" |

## Install / first run

1. New website: upload `form-vault-X.zip` from the latest GitHub Release,
   activate. A website that has the plugin in the folder `divi-form-vault`: see
   "Move a website" below.
2. It needs Divi (theme or builder plugin) or Contact Form 7. With neither, the
   plugin loads safely (admin + data available) and says "No supported form
   found".
3. On a site with the old "Divi Contact Form DB" or "Advanced CF7 DB": a notice
   offers to copy their enquiries, until somebody imports or presses "Not now".
   After that, also after an update that knows one more old plugin, the button is
   under Settings > Data & Privacy. Nothing starts without a click. The page goes
   on by itself and says at the end "655 of 655". Then it deactivates the old plugin (or tells you to),
   but not when one enquiry could not be copied. Old data is never modified or
   deleted. An enquiry that both plugins saved at the same time is not copied, and
   entries in the trash of the old plugin stay there. Pressing again copies only
   what was never copied: a copied lead that somebody deleted in Form Vault stays
   deleted. One that Form Vault saved itself, and that was deleted before the first
   import, comes back from the old plugin, because nothing about it is kept.
   For this the option `dfv_import_copied` keeps the numbers of the copied
   entries, nothing else. Version 1 did not keep them. If its import left
   something out, a lead that was deleted before the update can come back, and the
   text above the button says so. When the database does not answer, the import
   stops, the old plugin stays on, and the button goes on from there. When a
   person asks to be erased, delete the enquiry in the old plugin too.
4. Configure under **Form Vault > Settings**: **Settings**
   (attribution, spam, GA4) and **Data & Privacy** (what is stored, export,
   manual delete tools, legacy import, uninstall behaviour). **Guide** explains it.
   Defaults are sane; a new site works out of the box.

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
  puts the signatures `<zip>.sig` of BOTH zips on the Release in `form-vault`, never
  one in `divi-form-vault`.

**Every update is signed (since 2.3.0).** Before WordPress unpacks an update of
Form Vault, `DFV_Updates::download()` asks for the signature and looks at the zip.
Without a good one nothing is installed, and the website keeps its version. GuardNgin
does the same when it installs Form Vault. What is signed: `form-vault release` or
`divi-form-vault release`, the version, and the SHA-256 of the zip, each on a line. A
zip that a person uploads by hand is not looked at. **A mistake in that class would
cut every website off from updates**, so try each change of it with a real update of a
local website in both folders before a release. The public key is in that class and in
`bin/sign-release.php`. A new key needs a version in between that knows both.

Two builds of one commit give the same zips, bit by bit. The script needs that: the
signature of the old zip is public before the old zip is.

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
The files that visitors sent are deleted with their lead: those of Divi forms (see "A file in a
Divi form") and those of an old plugin (see "Files" under "Import from Advanced CF7 DB"). Of a file
in Contact Form 7 only the name is saved.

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
- `form_vault_import_status()` - how far the import from the old plugins is:
  `found`, `plugins` (names of the old plugins that have enquiries here),
  `readable`, `running`, `done`, `complete`, `moved`, `left`. The numbers are for
  all old plugins together.
- `form_vault_import_step()` - copies the next piece and gives the same, with
  `ok`. The caller checks the rights and the nonce, and switches the old plugins
  off, only when `complete` is true. A caller that names the old plugin to a
  person takes the names from `plugins`: since 2.2.0 there can be two.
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

Another plugin can have a copy of this folder inside. It does not need
`form-vault.php`, `uninstall.php` and `lib/`. It does this:

1. **Start:** `require_once` of `includes/boot.php` in its main file, not later
   than `plugins_loaded`. When the single plugin Form Vault is switched on too, the
   first one of the two works and the other one does nothing. Both use the same
   table and settings.
2. **Say that it is there:** write its own plugin file (`name/name.php`) in the
   option `form_vault_home`. As long as that file is there, deleting the single
   plugin Form Vault (2.1.0 or newer) never deletes the leads, also with "Delete
   all data on uninstall" on and also while the other plugin is switched off.
   Versions before 2.1.0 do not know this option: update the single plugin first.
3. **Switched on and off:** call `DFV_Activator::activate()` and
   `DFV_Deactivator::deactivate()` (load `includes/class-dfv-activator.php` and
   `includes/class-dfv-deactivator.php` first). WordPress does not run our own
   hooks for a file inside another plugin.
4. **Menu:** the filter `form_vault_menu_parent` gives the slug of its menu, then
   the three screens stand there. Without it Form Vault has its own menu. The menu
   of the other plugin must be there before `admin_menu` priority 20.
5. **Its uninstall** must not delete the table or the options `dfv_...` unless a
   person clearly asked for it. The leads are data of the client.

Updates come with the other plugin: boot.php does not load ours. Not decided yet,
because no plugin does this today: what the settings "Automatic updates" and
"Delete all data on uninstall" do there, and other words for "Settings" and
"Numbers" in a menu that has its own.

## A file in a Divi form
Since 2.4.0, with Divi 4. In the Divi Builder, give a field of the type "Input Field" the Field ID `fv-file` (a second
one: `fv-file-2`, `fv-file-photo`). A field inside a Divi form has no CSS class of its own, so the ID says it.

- JPG, PNG or PDF, up to 10 MB, or less when the server allows less (`upload_max_filesize`, `post_max_size`).
- The browser sends the file at once to `admin-ajax.php?action=dfv_upload`. That address is open to everybody, but it
  takes a file only with the proof that is in a page with such a field. Limits: 20 files an hour and 50 a day from one IP
  address (filter `dfv_uploads_per_ip`), 1,000 files or 1 GB a day for the website, and 200 MB of the disk stay free.
  So two addresses can still fill 1 GB a day, but they leave an enquiry for every file that stays. The 200 MB are those
  of the disk of the server, not of the hosting package.
- Behind a proxy or Cloudflare all visitors can have the same IP address for PHP. Then use the filter `dfv_client_ip`.
- Files wait in `uploads/form-vault-files/new/`, one day. When Divi accepts the form, they move to
  `uploads/form-vault-files/fv-<32 letters and digits>.<jpg|png|pdf>`, and the lead gets the note `_files`.
- The folder is closed by `.htaccess`. On a server that does not read it (nginx), close it in the configuration of the
  server. Settings > Data & Privacy warns when the folder is open, and says so when it could not find out.
- The email has the files when they are not over 5 MB together. Otherwise it has the address of the enquiries.
- When the upload does not work, the visitor can send the form without the file, and the field says so.
- "Delete all data on uninstall" deletes this folder too. A file without a lead (an older database was put back) stays,
  and the settings count it.
- WordPress before 6.2 cannot give a file in an email another name. There the email has `fv-<32 letters and digits>.pdf`.
- Divi 5: not supported, the field stays a normal text field.
- GuardNgin needs version 1.5.17 to test such a form.

## A phone number with a country code in a Divi form
Since 2.5.0, with Divi 4. In the Divi Builder, give a field of the type "Input Field" the Field ID `fv-phone`.

- The first country: from the Field ID, then from the time zone of the website, then from its language (not `en_US`, every
  new WordPress has it), else Malaysia. Nobody looks up the IP address of a visitor.
- In the Field ID, two letters after `fv-phone-` are a country (ISO 3166): `fv-phone-sg`. More than one puts these at the
  top of the list: `fv-phone-my-sg-id`. The first part that is no country ends it: `fv-phone-sg-office`, `fv-phone-office`.
  Careful with a name of two letters: `fv-phone-no` is Norway.
- The browser sends the number as it was typed and the country beside it (`dfv_phone[...]`). `DFV_Phone::whole()` makes
  one text of both before Divi reads the field, so the email, the check for a required field and the lead have it.
- `+65...` and `0065...` win over the chosen country, and `01165...` with a country that has the code 1. A 0 at the start goes
  away only where the country drops it. When it is not sure what the number means, or it is too short or too long for the
  country, it stays as it was written, with the country and its code beside it: `6041234567 (Malaysia, +60)`. A code that several countries have gets no name, unless the visitor chose one of them.
- No number is refused. "Allowed Symbols", "Minimum Length" and "Maximum Length" of the field do not count.
- Without our script it is a normal field, and the number is sent as it was typed.
- `includes/phone-countries.php` and `assets/img/dfv-flags.webp` have the same order. Change both together.
- Divi 5: not supported, the field stays a normal text field.
- A page with such a field loads about 42 KB more, 32 KB when the server compresses; a page without one loads nothing.

## Import from Advanced CF7 DB

Its code from version 1.3.0 to 2.1.8 was read on 2026-12-31. The two tables are
`cf7_vdata` (number, time) and `cf7_vdata_entry` (one row for each field).

- **Time.** The field `submit_time` is the time of the website, but up to version
  1.9.2, together with Contact Form 7 since 5.1, it is GMT by mistake. The column
  `created` is GMT. When both say the same, it is such an entry and `created` is
  taken. In all other cases `submit_time` is taken, because for an entry that came
  from a CSV file `created` is only the time of that import. One case cannot be
  seen: `created` can be shifted when the database moved to a server with another
  time zone, or for one hour a year when that server has summer time. Then entries
  up to version 1.9.2 can be some hours wrong.
  Compare two or three with their emails.
- **Codes of HTML.** Up to version 1.8.7 it saved `&amp;` for `&`. That is turned
  back when the whole text looks like it. So the rare visitor who typed `&amp;`
  gets `&`.
- **Files** stay in `uploads/advanced-cf7-upload`, so keep that folder. The lead has
  the address. Form Vault keeps no files of Contact Form 7: when the old plugin is off, a new file is
  only in the email.
  - Since 2.3.0 the page of an enquiry has a link to download the file, for people who
    may see the enquiries. So the folder can and should be closed for the public.
  - The file is deleted with its enquiry: by a click, by days, by age, and by Tools >
    Erase Personal Data. That is for good, also when the old plugin still has the
    enquiry.
  - `DFV_Files` is the only place that knows these files. An address counts only when
    it is the whole text of a field, in a lead with `_legacy_ref` from this old plugin (or in the note below),
    and the file is really in that folder. A file stays when another lead still has its
    address: a visitor can type the address of a file of another person. What is left: when that other enquiry is not in
    Form Vault, its file is deleted with the enquiry of the visitor who typed the address.
  - The names are written in the option `dfv_files_left` before the lead is deleted, and
    leave it with the file. The daily clean-up tries the rest again. `dfv_files_log` has
    the time and the number of the enquiry, no names.
  - When both plugins were on, Form Vault saved the lead itself, with only the name of the file, and the import does not
    copy it a second time. It writes the note `_files` into that lead instead: field => name of the file in the folder.
  - Not deleted: a file that belongs to no lead (the settings say how many there are),
    and all files when the plugin is deleted, also with "Delete all data on uninstall".
- **Both plugins on at the same time:** the same enquiry is not copied. The answer
  to a captcha or quiz (a field with that word in its name) does not count for
  this, and the name of a file is enough. Any other text that only the old plugin
  has makes it an enquiry of its own.
- The IP address is copied when the setting for it is on.
- The form has the name of today. A form that is deleted is called "Form 12".
- An enquiry with only empty fields is not copied, and the page says how many.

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
