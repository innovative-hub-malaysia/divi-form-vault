=== Form Vault ===
Contributors: innovativehub
Tags: contact form, leads, contact form 7, divi, ga4
Requires at least: 5.8
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 2.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps a copy of every enquiry sent through a contact form (Divi, Contact Form 7), with its campaign, page and device.

== Description ==

The contact forms of Divi and Contact Form 7 send an email and store nothing.
When that email is lost, the enquiry is lost. Form Vault keeps a copy of every
submission in a database table of its own as an attributed lead (UTM source / medium / campaign,
landing page, referrer, submit page, and device), gives sales a backend to
read and export the leads, says which of them were not sent by email, shows
which pages and campaigns produce leads, and forwards each lead to GA4 as a generate_lead
event.

Ground rules:

* Does not build or modify the form. Divi and Contact Form 7 keep owning
  rendering, validation, and the notification email. This plugin only records
  what was submitted. Two exceptions: a Divi field with the Field ID fv-file
  becomes a button for a file, and one with the Field ID fv-phone gets a country
  code in front.
* Contact Form 7: an enquiry is saved when the email was sent and also when it
  failed, and the lead says which. Files, captcha answers and spam are not saved.
* The capture core is generic; each form source is a pluggable adapter, so
  other form plugins can be added later without a core rewrite.
* Reusable - no hardcoded client names, fields, or copy; everything is
  configured in Settings.
* You control the data (PDPA). It stores IP and attribution, so it provides
  export and delete tools, and it works with the personal data tools of
  WordPress. Leads are kept for 5 years. You can choose 1 to 10 years, or "Keep
  until I delete them".

Works on any site with Divi or Contact Form 7. If the site previously used the plugin
"Divi Contact Form DB" or "Advanced CF7 DB", its enquiries can be copied into
Form Vault with one button. Files that visitors sent through "Advanced CF7 DB" stay
in the folder of that plugin. Form Vault offers them on the page of the enquiry and
deletes them with it.

== Flags and country codes ==

The pictures of the flags come from International Telephone Input 25.3.0 by Jack
O'Connor (https://github.com/jackocnr/intl-tel-input), MIT licence, see
assets/img/dfv-flags-licence.txt. They were put into one smaller picture. The
country codes and the usual length of a number were read from the same package,
which has them from libphonenumber by Google (Apache License 2.0). Nothing of it
is asked from another server.

== Changelog ==

= 2.5.0 =
* New: a field for a phone number with a country code in a Divi 4 contact form.
  Give a field of the type "Input Field" the Field ID fv-phone. The visitor chooses
  the country from a list with flags, or searches for it. The email and the saved
  enquiry have the whole number, for example "+60 12 345 6789 (Malaysia)". The first
  country is the one of the website; fv-phone-sg starts with Singapore. No number is
  refused. A website without such a field loads nothing. Settings > Guide says more.
* Better with WP Rocket: "Remove Unused CSS" keeps the styles of the fields for a file
  and for a phone number.
* Works on a server without the PHP extension mbstring.

= 2.4.1 =
* Fixed: the field for a file did not take the colours and the border that a Divi
  form gives its fields.
* Fixed: on some servers the very first file of a website was refused. The visitor
  could try again, or send the form without it.

= 2.4.0 =
* New: a visitor can send a file with a Divi 4 contact form (JPG, PNG or PDF, up to
  10 MB). Give a field of the type "Input Field" the Field ID fv-file. The file
  comes with the email of the form, and it can be downloaded on the page of its
  enquiry. It is deleted together with the enquiry. A website without such a field
  takes no files. Settings > Guide says more.

= 2.3.1 =
* Changed: the code is tidied up and shorter. Nothing on the screens, in the
  settings or in the saved enquiries is different.
* Fixed: when the table cannot be created, the notice shows the real error of the
  database.

= 2.3.0 =
* New: a file that a visitor sent through the old plugin "Advanced CF7 DB" can be
  downloaded on the page of its enquiry, also when its folder is closed for the
  public. Only for people who may see the enquiries.
* Changed: such a file is deleted together with its enquiry, also when the enquiry
  is deleted because of its age or because a person asked to be erased. Settings >
  Data & Privacy says how many files there are and which ones were deleted. A file
  that belongs to no enquiry stays.
* Security: an update is installed only when it is signed by us.
* Changed: a new table is InnoDB, also on a server whose standard is MyISAM.

= 2.2.0 =
* New: copies the enquiries of the old plugin "Advanced CF7 DB" too, with their
  date and fields, after a click. A site with two old plugins needs one click for
  both. Nothing is deleted in the old plugin. Files that visitors sent are not
  copied, only the address of each file.
* Changed: the import says the name of each old plugin and how many enquiries it
  has.
* For developers: another plugin can have Form Vault inside, see README.md.

= 2.1.0 =
* New design, the same as GuardNgin. The menu is now Enquiries, Numbers and
  Settings.
* New: "Needs you now" shows the enquiries that were not sent by email. Copy one
  for the person who answers, then press "Done". "Undo" takes it back. The list
  can show only these, and the file for Excel has the same.
* New: together with GuardNgin this also works for forms of Divi and for old
  enquiries. What nobody checked yet says "Not checked yet".
* New: an enquiry that the old plugin "Divi Contact Form DB" saved twice is shown
  and counted once. Nothing is deleted: the second copy is kept, and it goes only
  when you delete the enquiry.
* New: the file for Excel has one column for each field of the form, and says if
  the email was sent.
* Changed: the boxes to tick are behind "Choose several".
* Security: a visitor cannot write the notes that Form Vault keeps with an
  enquiry.

= 2.0.0 =
* New name: Form Vault. Your leads and settings stay. A site with the folder
  divi-form-vault keeps that folder and goes on getting updates.
* New: saves the enquiries of Contact Form 7, also when the email failed. On a
  site that updates from 1.2.0 this starts by itself; the GA4 event for these
  forms stays off until you switch it on under Settings.
* New: form tests. A submission with a field that starts with IHTEST is shown
  as "Test", is not counted and is deleted after 30 days. "Mark genuine" keeps it.
* New: leads are kept for 5 years. Under Settings > Data & Privacy you can
  choose 1 to 10 years, or "Keep until I delete them", and you see how many leads
  are older. Nothing is deleted in the first 30 days, or in the 30 days after you
  choose a shorter time, and a notice says how many leads will go and when.
* New: works with "Export Personal Data" and "Erase Personal Data" of WordPress.
* New: the functions form_vault_status() and form_vault_has_test() for other
  plugins.
* New: a Divi form has a name: the title of its page, with a number for a second
  form on the page. You see it in the list, the filter, the CSV export and "By
  form". For older leads it is only shown, nothing saved is changed.
* New: on a phone the list shows who sent each lead.
* Improved: the import from "Divi Contact Form DB" works in pieces and says how
  many of the old enquiries are in Form Vault. An enquiry that both plugins saved
  is not copied, and one from the trash of the old plugin is not either. A lead
  that you deleted in Form Vault does not come back when you import again. If you
  deleted it before this version and the plugin cannot know that, it warns you.
  Imported leads that are too old are not deleted in the first 30 days.
* Fix: the label of a field in a Divi form stays when it is in Chinese or another
  language. Before, it was saved as a code. Older leads stay as they are.
* Fix: that import did not find the old plugin in the folder
  sb_divi_contact_form_db and left it on.
* Fix: a lead could be lost when a text was too long or had a character that
  the database refused, for example an emoji in the title of the page or a long
  campaign name in Chinese. Fields with a name in Chinese are no longer dropped.
* Fix: an apostrophe or a quotation mark in a Divi form was saved with a
  backslash before it. Leads from before this version stay as they are.
* Fix: Excel shows names in Chinese and other languages in the CSV export.
* Fix: wp-admin says so when the table with the submissions is missing.
* Fix: the page of one lead fits on a phone.
* Fix: search now finds text in Chinese and other languages.
* Security: a visitor could write a text that became a formula in the CSV
  export. The import of old submissions no longer builds PHP objects from
  stored text.
* Fix: "Delete by date range" now refuses a date that does not exist. Before,
  it could delete more than the range.

= 1.2.0 =
* New: a Guide tab under Settings - a plain-language FAQ for whoever runs the
  site (what the plugin does, the lead states, filters and export, reading
  Analytics, every setting, PDPA deletes, troubleshooting). Also reachable
  from the FAQ link on the plugin's row on the Plugins screen.
* New: automatic updates can be switched off per site under Settings >
  Updates (default stays on). Off means new versions are still offered on the
  Plugins screen, just not installed by themselves. The wp-config constant
  DFV_DISABLE_AUTO_UPDATE still wins when defined.
* New: Mark as read / Mark as unread bulk actions on the Submissions list.
* Improved: hovering a bar in the Analytics "Lead flow - last 30 days" chart
  now shows that day's date and lead count instantly.

= 1.1.1 =
* Fix: every date and time in the admin now follows the WordPress Timezone
  setting. The Submitted column, the lead detail, the Analytics trend and
  its 30-day / 7-day windows, and the date-range filters (list, CSV export,
  privacy delete) were all shown and compared in GMT, so a Kuala Lumpur site
  ran eight hours behind and a lead sent after midnight counted on the day
  before. Storage is unchanged (still GMT). The CSV export keeps every
  existing column in place and appends a site-time `submitted_at_local`.

= 1.1.0 =
* Updates now come from Innovative Hub's GitHub repository through the normal
  WordPress update flow: the Plugins screen shows "update available" and the
  plugin auto-updates by default (define DFV_DISABLE_AUTO_UPDATE to opt out).
  Sites on 1.0.0 need one manual upload of this version first.
* Description no longer presents the plugin as a replacement for Divi Contact
  Form DB - it works on any Divi site; the legacy import stays optional.

= 1.0.0 =
* First stable release. Full release review passed: every admin handler
  nonce+capability guarded, all stored (visitor-controlled) output escaped,
  SQL confined to the store/installer/importer with prepared statements and
  whitelisted columns, CSV formula-injection neutralised, handler/nonce/option
  inventories reconciled, no client-specific references anywhere.
* Proven on the first production site: activation with table-creation
  self-heal, backend screens, settings, and the complete legacy migration
  from the premium "Divi Contact Form DB" (old plugin retired).

= 0.1.8 =
* Analytics layout on a single aligned grid: one shared container width, KPI
  row 5-up, source cards 3-up, breakdown cards 2-up - every row shares the
  same left/right edges (responsive collapse on narrow screens).

= 0.1.7 =
* Legacy import v3 for the premium "Divi Contact Form DB": the whole record
  lives inside ONE wrapper meta (sb_divi_cfd) with the field list and page
  info nested as JSON strings inside it - the importer now unwraps the outer
  layer (array / serialised / JSON / slashed) and decodes the nested data,
  with the email sibling meta as a last-resort fallback. Verified against
  all three storage variants in simulation.

= 0.1.6 =
* Legacy import maps the premium "Divi Contact Form DB" (divi_cf_db) EXACTLY:
  the JSON {label,value} field list (slashed-JSON now decoded), page from its
  extra meta, clean submitted time; noise metas (raw POST dump, field
  definitions, read flags) excluded. Re-running after deleting earlier ugly
  rows imports them clean.
* Import-result notice is a true one-shot (transient-backed) - refreshing the
  page no longer resurrects it.
* Analytics polish: proper empty state for the 30-day flow (no more stub
  bars), baseline + date axis, zero-day bars muted, linked KPI numbers read
  as links, By-form no longer links labels the list cannot filter by.
* Submission detail shows humanised field labels (email-address -> Email
  Address).

= 0.1.5 =
* FIX the silent root cause found on the first site: the submissions table
  was never created (strict-mode zero-date default + a composite VARCHAR(191)
  index over the 767-byte limit killed the CREATE, dbDelta swallowed it, and
  every capture/import insert then failed). Schema is now shared-host-proof
  (no zero-date default, single-column indexes), creation is VERIFIED after
  dbDelta with a direct-CREATE fallback that captures the real DB error, the
  schema version is only stamped on success (so it retries until healthy),
  and a missing table shows a red admin notice with the DB error.
* DB schema 1.0.1 - existing installs self-heal on first load after update.
* Uniform section dividers on the Settings tab too.

= 0.1.4 =
* Data & Privacy: uniform section dividers; delete tools reduced to the date
  range (single rows and per-email cleanups moved to the Submissions list,
  which now has a per-row Delete action).
* Import results now report a reason breakdown (imported / already imported /
  unmappable / insert-failed) and capture the database error on failures.

= 0.1.3 =
* Legacy import: lossless post_content fallback, on-screen skip diagnostics,
  explicit post-status list.

= 0.1.2 =
* Backend restructure: six thin settings tabs + a standalone Privacy page
  collapsed into two real tabs - Settings (attribution, spam, GA4) and
  Data & Privacy (storage, export, delete tools, legacy import, uninstall).
* Analytics redesigned around the owner's questions: KPI row with deltas and
  action links, a "Needs attention" list of unread leads older than 3 days,
  linked top pages / sources / campaigns with share-of-total, lead flow.
* Legacy import now detects the premium "Divi Contact Form DB" (CPT
  divi_cf_db) via an adaptive mapper that harvests fields, page, form, and
  date from any meta shape without losing data.

= 0.1.1 =
* Legacy import now maps the real "Contact Form DB Divi" storage exactly
  (CPT lwp_form_submission + its meta), confirmed against the plugin source;
  its slug added to the auto-deactivation matcher.
* Divi submit-hook signature confirmed against the same reference (Divi 4/5).
* Onboarding no longer self-dismisses when detection finds nothing - the
  import offer survives until it runs or is explicitly dismissed.
* Plugin header description shortened under 200 characters (house rule).

= 0.1.0 =
* Initial build, all stages: scaffold + submissions table (Stage 0), capture
  core + Divi adapter (1), one-click legacy import + onboarding (2),
  attribution capture (3), spam flagging (4), backend submissions view (5),
  analytics dashboard (6), GA4 generate_lead push (7), privacy tools + docs (8).
* Not yet verified on a live WP + Divi runtime - see QA-CHECKLIST.md, starting
  with the two TO-VERIFY gates (Divi submit hook, old-plugin storage).
