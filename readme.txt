=== Vital Addons for LearnDash ===
Contributors: lmscrafter, mmubashirtaqi
Tags: learndash, lms, elearning, course completion, certificates
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

36 free LearnDash add-ons to autocomplete lessons and topics, add front-end login, let learners resume courses and show earned certificates.

== Description ==

**Vital Addons for LearnDash** is a free toolkit for WordPress course creators. Give learners one place to sign in, resume a course and download their certificates. Choose when lessons count as complete and who can access course content.

Open **LearnDash LMS → Vital Addons** to search all 36 modules. Switch on the ones you need, open **Settings** to configure them and click **Save changes**. Every module starts off. No Vital Addons license key or subscription is required.

= Add front-end login, a resume button and a certificate list =

Enable the matching modules, then use a Shortcode block to add any of these tools to a WordPress page.

* **Front End Login** — Add `[vital_login]` to a public page for sign-in and password recovery. Use `[vital_login_modal]` for a popup.
* **Resume Learning** — Put `[vital_resume]` on your learner dashboard. The button takes each learner back to their last eligible course step.
* **Certificate Controls** — Add `[vital_certificates]` to an account page to list the learner's earned course, quiz and group certificates. You can also use a block or widget.

To build a learner dashboard, use **Login/Logout Redirects** to send learners to your “My Courses” page when they sign in. Place the resume button above the courses and the certificate list below.

= Autocomplete LearnDash lessons and topics =

Mark a welcome lesson complete when a learner opens it. Keep the **Mark Complete** button on practical exercises. You can choose different rules for different steps.

* **Autocomplete on Visit** — Complete eligible lessons and topics when a learner opens them. Override the default on individual steps.
* **Autocomplete After Quiz Pass** — Complete an eligible parent lesson or topic when the learner passes its quiz.
* **Autocomplete After Quiz Grading** — Complete the parent step when manual grading is finished and the learner has passed.
* **Autocomplete After Form Submission** — Connect a form to a step and complete it after a qualifying submission. Supports Gravity Forms, Elementor Pro's classic Form widget and Contact Form 7.

= Add login and logout links to your menus =

* **Log In/Log Out Menu Links** — Show the right action for each visitor's login status.
* **Login/Logout Redirects** — Choose where users land on your site after signing in or out.
* **Menu Item Visibility** — Show a menu item only to signed-in users or only to visitors who are signed out.
* **Login-State Content** — Use a block or shortcode to show different content before and after login.
* **Hide Admin Bar** — Hide the WordPress toolbar for selected non-administrator roles.

= Customize Focus Mode and course navigation =

* **Focus Mode** — Greet learners by first name, expand lessons in the sidebar and adjust comment settings.
* **Next-Step Controls** — Hide forward navigation or add a missing Next Step link when the learner has access to the destination.
* **Breadcrumbs** — Show the path from course to lesson to topic with a block or `[vital_breadcrumbs]`.
* **Course Steps in Menus** — Add lessons, topics and quizzes to WordPress menus.
* **Disable Mobile Autoplay** — Turn off autoplay for supported LearnDash videos on mobile.

= Control course access and sample lessons =

* **Sample Lesson Controls** — Require login for samples or change the sample label.
* **Not-Enrolled Redirect** — Send visitors who are not enrolled to a page you choose.
* **Completed-Step Access** — Let learners review completed lessons and topics after access expires on selected courses. See the FAQ for the limits.
* **Bulk Course Access** — Preview up to 100 Open courses, then switch them to Closed in batches of 10. Roll back a batch if needed.
* **Access Mode Restrictions** — Limit the access modes available to course editors who are not administrators.

= Change course messages, prices and buttons =

* **Completion Message** — Write the message learners see after completing a course.
* **Prerequisite Message** — Explain what learners need to finish first and add an optional link.
* **Empty Course Message** — Choose what to display when a course list is empty.
* **Button Labels** — Rename buttons for Closed courses, Stripe payments and Course Grid.
* **Hide Course Price** — Hide the price displayed by LearnDash.
* **Course Points Precision** — Display course points with zero to four decimal places.

= Test quizzes and manage learner profiles =

* **Admin Quiz Testing** — Test quizzes as an administrator without changing saved attempt limits.
* **Continue After Failed Quiz** — Show the LearnDash Continue button after a failed attempt. The result stays recorded as a failure.
* **Assignment & Essay Comments** — Close assignment comments to learners and hide selected entries from Dashboard Activity.
* **Profile Controls** — Show group memberships and choose whether to display course points and other profile sections.

= Manage course editing, archives and email =

* **Classic Editor** — Choose which LearnDash content types use the WordPress Classic Editor.
* **Taxonomy Archives** — Control course category and tag archives.
* **ProPanel Email Sender** — Set the sender and reply-to address for LearnDash ProPanel emails.
* **Email Sandbox** — Pause outgoing WordPress email during testing and optionally set a time for delivery to resume.

= Match the login form and learner tools to your site =

Use the **Design** tab to inherit your theme's styling or start with a preset. Preview colors and typography at different screen sizes. The settings apply to components added by Vital Addons. Native LearnDash elements keep their existing styles.

= Requirements and support =

Course features require [LearnDash LMS](https://www.learndash.com/), sold separately. The login, menu visibility, login-state content, admin bar and email sandbox tools can also run without LearnDash. Modules that depend on Course Grid, ProPanel or a form builder need the corresponding plugin.

Open **Details** on any module for setup instructions and limits. Ask questions or suggest a feature in the [Vital Addons support forum](https://wordpress.org/support/plugin/vital-addons-for-learndash/).

LMS Crafter develops Vital Addons. It is not affiliated with, endorsed by, or sponsored by LearnDash.

== Installation ==

1. In WordPress, open **Plugins → Add New**, search for “Vital Addons for LearnDash” and click **Install Now**. To install a ZIP, choose **Upload Plugin** instead.
2. Activate **Vital Addons for LearnDash**.
3. Open **LearnDash LMS → Vital Addons**. If LearnDash is inactive, open **Settings → Vital Addons**.
4. Search for a module, read **Details** and switch it on. If it has **Settings**, make your choices and click **Apply settings**.
5. Click **Save changes** on the dashboard. You can use **Undo** before saving to discard pending edits.
6. Add the block or shortcode where needed. Test changes on a staging site with a learner account before rolling them out.

== Frequently Asked Questions ==

= Are all 36 add-ons free? =

Yes. There is no trial period or usage quota for the included modules. All start disabled. LearnDash and other paid plugins you choose to integrate have their own licensing requirements.

= Do I need Pro for lesson completion, login or certificates? =

No. All four lesson completion modules, front-end login, Resume Learning and Certificate Controls are free. [Vital Add-ons Pro for LearnDash](https://lmscrafter.com/downloads/vital-add-ons-pro-for-learndash/) is a separate, optional plugin for tasks such as importing learners from CSV, setting a minimum lesson time and printing learner transcripts.

= Can I automatically mark some LearnDash lessons complete and leave others manual? =

Yes. Enable Autocomplete on Visit. Each lesson and topic can follow the global setting, use automatic completion or keep manual completion. LearnDash still checks access, progression, timers, video requirements, assignments and child quizzes. If a step is ineligible, the module leaves the native completion controls in place.

= How do I add a resume button for a specific course? =

Enable Resume Learning and add `[vital_resume course_id="123"]` to your page. Replace 123 with the course ID. Use `[vital_resume]` without an ID for the most recent course. The module records eligible visits and checks access before linking to a destination. Test with a signed-in learner who has visited a course step since you enabled the module.

= How do I redirect learners to their dashboard after login? =

Enable Login/Logout Redirects and enter the dashboard URL on your site. For a custom sign-in page, publish a public page with `[vital_login]` and select it as the Login page in Front End Login. Test login, logout and password recovery in a separate browser session.

= Which form submissions can complete a lesson or topic? =

Each form must opt in. The adapters support Gravity Forms 2.5+, Elementor Pro's classic Form widget and Contact Form 7. Elementor Pro and Contact Form 7 have been tested locally. The Gravity Forms adapter still needs testing on a licensed live installation, so check your workflow on staging. Elementor Atomic Forms, WPForms, Formidable Forms and Fluent Forms are unsupported.

= Can learners review completed lessons after course access expires? =

Yes, for selected courses where Completed-Step Access was active when LearnDash recorded the expiry. Learners can review completed, published lessons and topics only. They cannot resume unfinished steps or take quizzes. This feature does not restore enrollment, reconstruct access from older progress or override a manual revocation. Changing the rule, deactivating the plugin or changing enrollment removes retained review rights.

= Can I undo a bulk change from Open to Closed courses? =

Turning on Bulk Course Access leaves your courses unchanged. A conversion requires a preview and confirmation. Once applied, use the module's rollback action. The dashboard's Undo button only affects unsaved edits.

The module keeps one operation journal per administrator per site. Rollback restores access modes that still match that operation and reports conflicts for later changes. Clearing history, erasing that administrator's Vital Addons data or deleting plugin data on uninstall removes the journal.

= Which versions of WordPress, PHP and LearnDash do I need? =

Vital Addons requires WordPress 6.7+ and PHP 7.4+. Course integrations have been tested with LearnDash 5.1.9, 5.1.10 and 5.3.1. Earlier versions are unverified. A module is unavailable if a required API is missing.

PHP 7.4 compatibility was checked by static analysis. Runtime tests have used PHP 8.1, 8.2 and 8.5. LearnDash 5.1.9 can emit notices on PHP 8.4 and 8.5, and LearnDash 5.3.1 can emit deprecation notices on PHP 8.5. Choose a PHP version supported by your LearnDash installation.

= Can I use another LearnDash toolkit alongside Vital Addons? =

Vital Addons detects selected overlapping features in Uncanny Toolkit and PowerPack for LearnDash. Enable each overlapping feature in just one plugin and test on staging. Settings and shortcodes from other toolkits are not migrated automatically.

= Does Front End Login support CAPTCHA and two-factor authentication? =

WordPress handles passwords, sessions and reset keys. CAPTCHA is off by default. reCAPTCHA and Turnstile require separate rendering and server verification adapters. Without both, a selected provider shows “Needs setup” and blocks the attempt.

Rendering adapters can return approved container, label, input and textarea markup. Inline scripts, event attributes and embedded frames are removed. Load provider scripts through the WordPress script API and validate the submitted token on the server.

The optional WP 2FA adapter uses that plugin's native verification flow. REST verification, passkeys and other two-factor plugins are unsupported. Test enforcement and account recovery before replacing the core login page.

= Does Email Sandbox stop password reset emails too? =

Yes. Email Sandbox pauses all outgoing WordPress email, including password resets and emailed login codes. Avoid using it where users depend on these messages. An admin warning stays visible while the sandbox is active. Turn it off to resume delivery. Vital Addons does not log email bodies or passwords.

= Which pages should I exclude from caching? =

Exclude login, password reset and personalized learner pages from shared full-page caches. Purge page caches after changing access, visibility, redirects or design. Follow the cache rules required by your host, CDN and authentication plugins even when automatic purging is available.

Login-state visibility changes presentation only. Use access controls to protect private content. Nested blocks and shortcodes allow standard post HTML and form controls. Inline scripts, event handlers and embedded frames are removed.

= Will my existing settings and shortcodes keep working? =

Yes. The original `featurepack_` shortcodes still work alongside the `vital_` aliases. Saved settings and blocks retain their identifiers. Deactivate any prerelease FeaturePack installation before activating Vital Addons. Never run both together.

= What data does Vital Addons store and how can I delete it? =

Vital Addons stores module and design settings, configured course and menu metadata, optional account verification state, limited resume history per learner, records of observed course expiries and administrator bulk operation journals. Login throttling uses short-lived hashed fingerprints.

WordPress personal data export and erasure cover learner data and bulk journals. The WordPress Privacy Policy Guide includes suggested wording for your site.

Settings are kept by default. For deletion, enable **Help → Data on uninstall** before deleting the plugin. Short-lived safety markers and authentication throttles are cleared either way. Your posts, menu items, shortcode and block content, third-party form settings and unrelated data are preserved.

= Does Vital Addons contact external services? =

No. Vital Addons sends no telemetry, license checks or remote asset requests. Fonts, scripts and styles are bundled locally. Email uses your site's configured mail service. Optional integrations may contact their own providers under their own policies and settings. Vital Addons itself does not submit CAPTCHA requests.

= Can I get help setting up my LearnDash site? =

For plugin questions, use the [free support forum](https://wordpress.org/support/plugin/vital-addons-for-learndash/). LMS Crafter also offers [LearnDash setup and custom development](https://lmscrafter.com/learndash-developer/).

= Where is the source code? =

The plugin ZIP includes readable PHP, JavaScript and CSS. No build step is required. WordPress supplies its standard script libraries. LICENSE and THIRD-PARTY-NOTICES.txt describe the GPL and the license for the bundled Outfit font.

== Screenshots ==

1. Find the free modules you need on the Vital Addons dashboard. Each card shows what the module does and what it requires.
2. Choose whether to autocomplete lessons, topics or both when a learner visits them.
3. Let learners sign in and recover a password on your site. This example uses the Boxed template and LMS Crafter style.
4. Give learners a resume button, course breadcrumbs and links to earned certificates.
5. Personalize the greeting, expand lessons in the sidebar and manage comments in LearnDash Focus Mode.
6. Enter course IDs and preview an Open to Closed access change before you confirm it.
7. Preview your colors on a course completion message in the Design tab. Switch between desktop, tablet and mobile views.

== Changelog ==

= 1.0.3.4 =
* The Vital Addons admin header now shows the open book and checkmark from the WordPress.org listing. It appears on the Free and Pro tabs and adjusts to smaller screens.
* Learner pages, module behavior and saved settings are unchanged.

= 1.0.3.3 =
* Bulk Course Access preserves course materials and other settings on conversion and rollback, including edits made between the two operations.
* Autocomplete and Resume Learning ignore background requests. Quiz completion respects release dates and prerequisites. The final step no longer links to itself, and demo forms keep the manual completion button.
* Password reset emails require a usable reset link. Front End Login preserves forced sign-in requests, encoded return paths and plain permalink destinations.
* Email Sandbox stays off after reinstall. Missing or expired timers require an explicit restart, duration change or fresh activation of the module.
* Settings and Design reject competing stale saves. The Customizer respects newer design data, and network activation and deactivation stay within the current network.
* Fixed inactive plugin conflicts, mobile Vimeo controls, design contrast, zero decimal precision and the Undo status on unavailable cards. Free and Pro navigation tabs wrap on narrow screens.

= 1.0.3.2 =
* Companion add-ons (such as Vital Add-ons Pro) can show their own description in the settings header when their tab is open.
* Module behavior and saved settings are unchanged.

= 1.0.3.1 =
* Keep the settings header above notices and collect other plugins' page notices in a collapsible Site notices section.
* Keep Vital Addons save, error and Email Sandbox safety notices visible below the header.
* Rename the Installed Plugins action link from Modules to Settings.

= 1.0.3 =
* Renamed the plugin to Vital Addons for LearnDash.
* Added WordPress.org support forum links to the Help menu and to every module's Details dialog.
* Added a one-time, dismissible review request on the Vital Addons screen, shown two weeks after a module is first enabled.
* Made the Menu Item Visibility block-editor labels translatable.
* Rewrote the plugin description, FAQ and screenshot captions.
* Module behavior and saved settings are unchanged.

= 1.0.2 =
* Updated the plugin display name to Vital Addons for LearnDash – Free Course Toolkit.
* Refreshed the WordPress.org screenshot gallery to introduce the 36 free modules and their settings.
* Module behavior and saved settings are unchanged.

= 1.0.1 =
* Hardened verification, authentication throttling, password reset and redirect handling.
* Corrected course access, completion, bulk rollback, certificate, menu and admin behavior.
* Preserved the WordPress review output-escaping fixes and clarified administrator quiz-testing behavior.

= 1.0.0 =
* Initial WordPress.org submission of 36 optional free modules.
* Added a searchable module screen with accessible Settings and Details dialogs, staged Save/Undo and dependency guidance.
* Added shared Design settings with theme inheritance, presets and responsive preview.
* Added completion, course, navigation, certificate, profile, login and email utilities.
* Added completed-step review, confirmed bulk course conversion with rollback, editor access-mode restrictions and ProPanel sender controls.
* Included privacy export/erasure, preserve-by-default uninstall and readable source with third-party license notices.

== Upgrade Notice ==

= 1.0.3.4 =
Refreshes the Vital Addons icon in the WordPress admin area. No settings changes are needed.

= 1.0.3.3 =
Protects course settings and learner progress. Check Email Sandbox after reinstall and restart its timer only if you want to pause email.

= 1.0.3.2 =
Small settings-screen update for companion add-ons. Module behavior and saved settings are unchanged.

= 1.0.3.1 =
Keeps the settings header clear and adds a Settings link on the Installed Plugins screen. Module behavior and saved settings are unchanged.

= 1.0.3 =
Adds support forum links and makes more labels translatable. Module behavior and saved settings are unchanged.

= 1.0.2 =
Updated plugin display name and WordPress.org gallery. All 36 free modules and your saved settings are unchanged.

= 1.0.0 =
Initial submission. Existing settings are retained; newly added modules default to disabled. Back up your site before upgrading.
