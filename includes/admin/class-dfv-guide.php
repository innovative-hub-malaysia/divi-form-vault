<?php
/**
 * The tab "Guide" of the settings: questions and answers for the person who runs the website after us.
 *
 * @package FormVault
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class DFV_Guide
 */
class DFV_Guide {

	/**
	 * A read-only FAQ. Written for the person who inherits the site, not for
	 * us: plain language, one answer per question, no form. Keep it accurate
	 * to the code - a wrong guide costs more than no guide.
	 */
	public static function render() {
		$data     = '<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Settings_Page::MENU_SLUG . '&tab=data' ) ) . '">' . esc_html__( 'Data & Privacy', 'form-vault' ) . '</a>';
		$sections = array(
			__( 'What this plugin does', 'form-vault' ) => array(
				__( 'Why is it installed?', 'form-vault' ) => __( 'The forms of Divi and Contact Form 7 only send an email and keep nothing. When that email is lost, the enquiry is lost. Form Vault saves every enquiry in the database of this website, with the page and the campaign that brought it. The emails go out as before.', 'form-vault' ),
				__( 'Do I need to build or connect a form?', 'form-vault' ) => __( 'No. Every form of Divi and Contact Form 7 on this website is saved by itself. Form Vault changes a form only when you want a field for a file or for a phone number with a country code, see the next questions.', 'form-vault' ),
				__( 'Can visitors send a file with a Divi form?', 'form-vault' ) => __( 'Yes, with Divi 4. Open the form in the Divi Builder and add a field. Write fv-file as its Field ID and keep the type "Input Field". On the website the field is now a button for one file: JPG, PNG or PDF, up to 10 MB, or less when the server allows less. For a second file add a field with the Field ID fv-file-2. The title of the field is yours. The Divi Builder itself still shows a normal field.', 'form-vault' ),
				__( 'Can a phone number have a country code?', 'form-vault' ) => __( 'Yes, with Divi 4. Write fv-phone as the Field ID of a field and keep the type "Input Field". On the website the field now has a flag and a country code in front, and a click on it opens a list of all countries. The email and the enquiry have the whole number with the country, for example +60 12 345 6789 (Malaysia). The first country is the one of this website, from its time zone under Settings > General. You can choose it yourself with two letters: fv-phone-sg starts with Singapore, and fv-phone-my-sg-id puts Malaysia, Singapore and Indonesia at the top of the list. A second field needs another ID, such as fv-phone-office. No number is refused, so look at it before you call.', 'form-vault' ),
				__( 'Where do I find the files?', 'form-vault' ) => __( 'In the email of the form, when they are not over 5 MB together. Always on the page of the enquiry, where only people who may see the enquiries can download them. A file comes from a stranger: open it only when you expect it.', 'form-vault' ),
				__( 'Where do I find things?', 'form-vault' ) => sprintf(
					/* translators: 1: link to Enquiries, 2: link to Numbers, 3: link to Settings. */
					__( 'In the menu on the left, under Form Vault: %1$s, %2$s and %3$s.', 'form-vault' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Admin_List::MENU_SLUG ) ) . '">' . esc_html__( 'Enquiries', 'form-vault' ) . '</a>',
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Admin_Analytics::MENU_SLUG ) ) . '">' . esc_html__( 'Numbers', 'form-vault' ) . '</a>',
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . DFV_Settings_Page::MENU_SLUG ) ) . '">' . esc_html__( 'Settings', 'form-vault' ) . '</a>'
				),
			),
			__( 'The enquiries', 'form-vault' ) => array(
				__( 'What is "Needs you now"?', 'form-vault' ) => __( 'These people sent a form, but the email to you did not go out, or maybe not. Perhaps nobody knows about them. Open one, press "Copy the enquiry" and send it to the person who answers for this website. Then press "Done". It leaves "Needs you now", and nothing is deleted. A click on "Undo" takes it back.', 'form-vault' ),
				__( 'What do the words next to an enquiry mean?', 'form-vault' ) => __( 'Not sent = the email did not go out. Maybe not sent = the server stopped while it was sending. Sent = the mail server took the email; if somebody read it, we cannot see. No failure found = GuardNgin looked in the records of the website and found no failed email. Not checked yet = nobody looked so far. Not sent, done = somebody takes care of this person.', 'form-vault' ),
				__( 'How does Form Vault know if an email went out?', 'form-vault' ) => __( 'Contact Form 7 says it. Divi does not. For Divi, and for old enquiries, the plugin GuardNgin compares them with the records of the plugin that sends the emails.', 'form-vault' ),
				__( 'What is "New"?', 'form-vault' ) => __( 'Nobody has opened this enquiry yet. The number in the menu counts these. Open it, and it is not new any more.', 'form-vault' ),
				__( 'What is a "Test"?', 'form-vault' ) => __( 'A form where one field is IHTEST or starts with this word, or a test by the plugin GuardNgin. It is not counted and is deleted after 30 days. Is it a real enquiry? Open it and press "This is a real enquiry", then it stays.', 'form-vault' ),
				__( 'A real enquiry is under Spam. What now?', 'form-vault' ) => __( 'Open it and press "This is not spam". Then it is counted again. Nothing was blocked: the visitor saw the normal thank-you message, and the email went out as always.', 'form-vault' ),
				__( 'How do I change many at once?', 'form-vault' ) => __( 'Press "Choose several" above the list, tick them and press a button. You can delete them there too. Nobody can bring deleted ones back.', 'form-vault' ),
				__( 'How do I find one?', 'form-vault' ) => __( 'Write a name, an email address or a word in the search field. It looks in every field of the form. You can also choose a form or a time. A Divi form has no name of its own, so it has the name of its page, with a number when there are two forms on the page.', 'form-vault' ),
				__( 'How do I get them into Excel?', 'form-vault' ) => sprintf(
					/* translators: %s: link to the tab. */
					__( 'Press "Download this list for Excel" above the list. The file has exactly what the list shows, with one column for each field. Everything, with spam and tests, is on the tab %s.', 'form-vault' ),
					$data
				),
				__( 'What does "saved twice" mean?', 'form-vault' ) => __( 'The old plugin "Divi Contact Form DB" saved many enquiries two times. Form Vault shows and counts each one once. The second copy is kept, and it goes when you delete the first one.', 'form-vault' ),
			),
			__( 'The numbers', 'form-vault' ) => array(
				__( 'What is counted?', 'form-vault' ) => __( 'Enquiries without spam and tests, each one once. "Last 30 days" ends today. The bars for pages, forms and campaigns count all since the first one. Point at a day to see its number.', 'form-vault' ),
				__( 'Why is "Came from" empty?', 'form-vault' ) => __( 'A visitor has a campaign only after a click on a link with utm_source, utm_medium and utm_campaign in it. Put these into every advert, email and social link. A visitor who comes in another way has none.', 'form-vault' ),
			),
			__( 'The settings', 'form-vault' ) => array(
				__( 'Attribution model and window', 'form-vault' ) => __( 'A cookie remembers the campaign of a visitor for the number of days in the window. "Last touch" is the last campaign before the form was sent, "First touch" the first one. Normally both are saved and the last one is shown.', 'form-vault' ),
				__( 'Spam protection', 'form-vault' ) => __( 'It only marks, it never blocks. So a mistake costs one click and never an enquiry. The captcha of the form works as before. What Contact Form 7 itself calls spam is not saved.', 'form-vault' ),
				__( 'GA4 tracking', 'form-vault' ) => __( 'Google Analytics and Google Ads can count the event generate_lead as a conversion. With Google Tag Manager on the website, leave the Measurement ID empty. Contact Form 7 has a switch of its own: leave it off when the website counts these forms already.', 'form-vault' ),
				__( 'Automatic updates', 'form-vault' ) => __( 'New versions come by themselves within about 12 hours. Switch it off under Settings > Updates if somebody has to test them first. Then you find them on the Plugins page and install them by hand. The link "Enable auto-updates" of WordPress does nothing for Form Vault, only the setting here does.', 'form-vault' ),
			),
			__( 'Data and privacy', 'form-vault' ) => array(
				__( 'What personal data is saved?', 'form-vault' ) => sprintf(
					/* translators: %s: link to the tab. */
					__( 'What the visitor wrote in the form, the files that came with a Divi form, the IP address and the name of the browser. The last two can be switched off on the tab %s. Nothing is sent to anybody, except the event for Google Analytics when it is on.', 'form-vault' ),
					$data
				),
				__( 'Somebody wants their data deleted (PDPA).', 'form-vault' ) => __( 'Search for the name or the email address, open the enquiry and press "Delete". Or use Tools > Erase Personal Data in WordPress: it deletes every enquiry in which one field is exactly this email address. Tools > Export Personal Data makes a copy for this person. Is the old plugin still there? Delete the enquiry there first.', 'form-vault' ),
				__( 'How long are enquiries kept?', 'form-vault' ) => __( '5 years. On the tab "Data & Privacy" you can choose 1 to 10 years, or "Keep until I delete them". Older ones are deleted for good, some every day. After an update, after an import of old ones, after you choose a shorter time, or after more than 30 days without a visitor, this starts only 30 days later, and a notice tells you before. Form tests are deleted after 30 days.', 'form-vault' ),
				__( 'What happens when the plugin is deleted?', 'form-vault' ) => __( 'The enquiries stay in the database. Only when "Delete all data on uninstall" is ticked on the tab "Data & Privacy", they go too, with the files that came through a Divi form.', 'form-vault' ),
			),
			__( 'When something is wrong', 'form-vault' ) => array(
				__( 'An enquiry is not here.', 'form-vault' ) => __( 'Look at these, one after the other. 1: the tab "Settings" says "Found" and names the plugin of your form. 2: it is under "Spam" or "Tests". 3: the form is of another plugin than Divi or Contact Form 7. 4: Contact Form 7 called it spam, or the form has the setting do_not_store. 5: a plugin for cache or security stopped the form. Then there is no email either.', 'form-vault' ),
				__( 'The dates are wrong.', 'form-vault' ) => __( 'They follow Settings > General > Timezone of WordPress. When they are some hours off, correct it there.', 'form-vault' ),
				__( 'Where are the enquiries of "Divi Contact Form DB" or "Advanced CF7 DB"?', 'form-vault' ) => __( 'They can be copied with one button: Settings > Data & Privacy > Import from the old plugin. The old plugin keeps its own copy, and pressing the button again never makes doubles. Files that visitors sent stay in the folder of "Advanced CF7 DB", so keep that folder. You can download a file on the page of its enquiry. When you delete the enquiry in Form Vault, its file is deleted too. A copied enquiry that you delete in Form Vault does not come back. If you deleted it before the update to version 2, it can, and the text above the button says so. The time in "Keep enquiries for" counts for them too, but not in the first 30 days, and a notice says how many go and when.', 'form-vault' ),
				__( 'Whom can I ask?', 'form-vault' ) => __( 'Innovative Hub makes this plugin. "View details" on the Plugins page shows the version and what is new.', 'form-vault' ),
			),
		);

		echo '<div class="fv-guide fv-tools">';
		foreach ( $sections as $title => $items ) {
			echo '<div class="fv-card fv-box"><div><h2>' . esc_html( $title ) . '</h2>';
			foreach ( $items as $question => $answer ) {
				echo '<details><summary>' . esc_html( $question ) . '</summary><p>' . wp_kses( $answer, array( 'a' => array( 'href' => array() ) ) ) . '</p></details>';
			}
			echo '</div></div>';
		}
		echo '</div>';
	}
}
