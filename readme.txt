=== Brain Alt Text ===
Contributors: braintum
Tags: alt text, accessibility, images, ai, media
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Suggests accessible alternative text for Media Library images, using the AI provider you connect in WordPress.

== Description ==

This is a development version. You find it under Media > Brain Alt Text.

* Choose and approve one AI provider that you connected under Settings > Connectors.
* Generate alt text for new uploads in the background.
* Count existing images without alt text, then decide whether to start.
* Review, edit, save or dismiss suggestions, and mark images as decorative or excluded.
* Set a language, facts about your business, preferred terms and prohibited terms.
* Limit the number of requests per day and per minute.

Existing alt text is never replaced automatically. The plugin fills the alt text in the Media Library. It does not change images that are already placed in posts and pages.

== External services ==

Nothing is sent until an administrator approves a provider in the settings. After that, the plugin sends a reduced copy of an image and your text settings to that provider, for new uploads if you switch this on, for a library run you start, or when you ask for a suggestion. The title of the image is sent only if you switch this on. Loading the list of models also contacts the provider. Links to the terms of the providers will be added here before release.

== Changelog ==

= 0.1.0 =
* Development version: generation engine, background queue, library run, review and settings.
