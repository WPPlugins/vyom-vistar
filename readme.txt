=== Vyom Vistar Leads ===
Contributors: weborainnovations
Tags: leads, crm, contact form 7, wpforms, fluent forms
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send every enquiry from Fluent Forms, Contact Form 7 and WPForms to your Vyom Vistar project. No API key, no code.

== Description ==

**You need a Vyom Vistar account with a paid plan to use this plugin.** Saving enquiries as CRM leads and fields needs a plan that includes CRM (Business). See https://vyomvistar.com.

1. Install and activate the plugin.
2. Open Vyom Vistar in the admin menu and click Connect.
3. Sign in to Vyom Vistar and pick a project.
4. Switch on the forms you want.

From then on each new enquiry is sent in the background, so visitors never wait. If Vyom Vistar cannot be reached the plugin tries again later.

The name, phone number and email are found automatically. Every other answer is sent with its question, for example "Budget: 10 to 20 lakh". Enquiries without a phone number are skipped.

== External service ==

This plugin connects to the Vyom Vistar service run by Webora Innovations (https://vyomvistar.com), at api.vyomvistar.com and app.vyomvistar.com.

* When you click Connect: your site address, site name, plugin version and a random one-time code are sent, and your browser opens app.vyomvistar.com to sign in.
* For each form you switch on, when you save, connect or click Sync fields: the form name and the question, type and options of each field that is sent (not the fields under "Never sent", and never any answers), so Vyom Vistar can keep them as CRM fields.
* For each enquiry from a form you switched on: the form name, the time, the page address (only campaign tags are kept from it), the name, phone number, email address and the other answers.
* Never sent: passwords, one-time codes, card, bank, Aadhaar, PAN and other identity numbers, captcha and security values, hidden fields and uploaded files (only the fact that a file was attached).
* When you disconnect or delete the plugin: a request to revoke this site's key.

Sending a form is not consent to WhatsApp marketing; Vyom Vistar records these contacts as "consent not recorded". The plugin suggests text for your privacy policy under Settings, Privacy.

Terms: https://vyomvistar.com/terms  Privacy: https://vyomvistar.com/privacy

== Frequently Asked Questions ==

= Do I need an API key? =
No. Connect signs you in and the plugin stores its own key, which is never shown.

= What happens to enquiries when the connection stops? =
They wait on your site for up to 30 days and are sent after you connect again. Their answers are deleted as soon as they are delivered.

== Changelog ==

= 1.1.0 =
* Every form field becomes a CRM field in Vyom Vistar when CRM is on (Sync fields).
* The settings screen lists every field that is sent.
* Email and phone are matched by the question, not by a field name that may be wrong.
* Clearer message when connecting is not available yet.

= 1.0.0 =
* First version.
