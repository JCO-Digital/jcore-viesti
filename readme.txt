=== JCORE Viesti ===
Contributors: jcodigital
Tags: jcore
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends all of the site's mail through J&Co Digital's mail router.

== Description ==

The plugin sends everything the site mails, such as form notifications, order confirmations and password resets, to J&Co Digital's mail router. The router checks that the site may use the sender's domain and delivers the mail. It replaces plugins such as Mailgun and SMTP2GO.

The plugin starts in standby and changes nothing until the site is connected and sending is turned on.

= Features =

* **No provider accounts on the site** – the site only has its own key, which can be replaced at any time.
* **Mail waits when the router is away** – it is stored on the site and sent as soon as the router answers again, for up to a week.
* **Safe staging sites** – the router holds mail from staging sites and copies, but login codes from Two Factor and password resets for editors still arrive.
* **Test mail** – from the settings screen or with WP-CLI, also in standby.
* **Multisite** – one connection for the whole network.
* **Automatic updates** – through the J&Co Digital update service.

= External services =

The plugin sends the site's mail to the mail router whose address is entered when the site is connected. The router is operated by J&Co Digital Oy. It gets each message in full (sender, recipients, subject, text and attachments), the site's address and the site's key, and passes the message on to an email provider. Nothing is sent before the site is connected, and until sending is turned on, only test mails are.

The plugin checks for updates against `https://update.jcore.fi`, operated by J&Co Digital Oy. It sends the plugin slug and the installed version, and the site URL as the request's origin. No visitor or content data is involved.

= Source code =

The readable source of the built assets is published at https://github.com/JCO-Digital/jcore-viesti.

== Installation ==

1. Upload the `jcore-viesti` folder to `/wp-content/plugins/`, or install the zip from the Plugins screen.
2. Activate the plugin.
3. Go to Settings → JCORE Viesti (on a network: Network Admin → Settings). Enter the router's address and the one-time code from J&Co Digital.
4. Send a test mail and check that it arrives.
5. Turn on sending, and deactivate any other mail plugin.

== Changelog ==

= 0.2.1 (2026-12-29) =

* Fix: status - recognize WordPress's own wp_mail() behind a symlink

= 0.2.0 =

* Feature: send the site's mail through the mail router
