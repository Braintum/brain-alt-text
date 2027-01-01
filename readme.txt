=== Brain Alt Text ===
Contributors: braintum
Tags: alt text, accessibility, images, ai, media
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI alt text with editorial control: blocked words, a review queue, request limits and a cost log. Uses the AI provider you connect in WordPress.

== Description ==

Brain Alt Text is for sites where someone is responsible for what gets published: shops with product names, organizations with a style guide, and teams that must answer for privacy and cost. It fills in missing alternative text with AI, but the site decides which words are allowed, what is sent, how much is sent and what is saved.

It uses the AI Client that is part of WordPress and the provider you connect under Settings > Connectors. There is no extra account, no credits to buy and no service of our own in between.

**What it focuses on**

* **Your words are rules, not hints.** Generated text that contains a word you blocked is never saved, also when the word is written joined or split. The check runs on your server, again right before saving.
* **Uncertain text waits for a person.** If the model is not sure, the text is too long, or the image or your settings changed meanwhile, the suggestion goes to a review list with the reason.
* **Decisions of people count.** Existing alt text is never replaced automatically. Suggestions you dismissed and images you marked as decorative are left alone by later bulk runs.
* **Privacy before the first request.** Nothing is sent until an administrator approves one provider. Images are reduced first, and camera and location data is removed.
* **Cost you can see and limit.** There are limits per day and per minute, and a log of every request with its tokens and, if you enter the prices, the estimated cost. The log holds no images and no texts.

**What it does**

* Shows how many of your images have alt text and how many are missing it.
* Adds an "Alt text" column to the list view of the Media Library, where you can generate, write or edit each text.
* Adds a filter for images without alt text and a bulk action for selected images.
* Adds a Generate button below the alternative text field, on the edit screen of an image and in the media popup.
* Fills in the whole library in the background. You see the number of images before you start.
* Writes alt text for new uploads, if you switch this on.
* Lets you review, edit, save or dismiss suggestions, one by one or several at once.
* Lets you mark images as decorative, or never send them to AI.
* Logs every request with status, tokens used and, if you enter the prices, the estimated cost.

**You stay in control**

* Only the provider you approved is used. You can withdraw the approval at any time.
* You set the language, facts about your business, preferred terms and extra instructions.
* Limits per day and per minute apply to all requests. You can pause or cancel at any time.

**Good to know**

* AI can be wrong. Review the text, above all for products, labels and people.
* Good alt text depends on how a page uses an image. The plugin cannot know this and does not guarantee that your site meets accessibility rules.
* The plugin fills the alt text in the Media Library. Images that are already placed in posts and pages keep the alt text stored there.
* Only JPEG, PNG and WebP files on your own server are supported. Animated images are skipped.
* If another plugin also writes alt text automatically, switch one of them off. Otherwise you may pay twice.

== Installation ==

1. Install and connect an AI provider under Settings > Connectors. The model must be able to read images.
2. Install and activate Brain Alt Text.
3. Open Media > Brain Alt Text. The dashboard shows the next step.
4. Choose the provider, read what is sent, then approve it. The plugin proposes a small model if the provider has one.
5. Try one image: open it in the Media Library and choose "Generate alt text".
6. Then do the rest from the dashboard.

== Frequently Asked Questions ==

= Which AI providers can I use? =

Any provider plugin that works with the WordPress AI Client and offers a model that reads images. The plugin is built to work with the official provider plugins for OpenAI, Anthropic and Google. Version 1.0.0 was checked with one live request to OpenAI. Anthropic and Google were checked with simulated answers only, not with the live services. Try one image first.

= What does it cost? =

The plugin is free. Your provider may bill each request, also failed ones. Expect at least one request for each image. The limits in this plugin count requests, not money, so set a spending limit with your provider as well.

The Log tab shows the tokens each request used. Providers do not send the real cost. If you enter the token prices of your model in the settings, the log estimates it.

= What does the log store, and for how long? =

Date, image, status, model, tokens, estimated cost and duration of each request. It does not store images, instructions or generated text. Entries are deleted after 90 days. You can change this time, keep them for good, or empty the log. You can filter by date range, status and what started the request.

= Will it overwrite my alt text? =

Not automatically. You can replace existing text yourself, one image at a time, after you have seen the suggestion.

= An image has an empty alt text on purpose. What happens to it? =

Images with an empty alt text are left out of a library run unless you include them. New uploads count as missing. Mark an image as decorative to leave it out for good.

= Nothing happens after I start. Why? =

The work runs through WP-Cron, which needs visits to your site. A waiting image says why it waits, and **Generate now** does it right away. If the work is late, the dashboard offers **Continue now**, which does the work while you keep the page open. When WP-Cron is disabled, a library run or bulk action you start also continues while its page is open. For quiet sites, or when WP-Cron is disabled, a server job is better; new uploads need it when WP-Cron is disabled. The dashboard also shows whether work is paused or stopped by a problem, and whether the daily limit is reached.

= Can I run it from a server cron job, without WP-Cron? =

Yes, with WP-CLI. Let your server run this every minute:

`wp brain-alt-text work --path=/path/to/wordpress --quiet`

If the job does not start, use the full paths of php and wp, because cron often does not know them. The settings show the complete line for your site and whether the job runs. The command processes waiting images, continues a bulk run and deletes old log entries. The approval, the limits and Pause apply as always. `wp brain-alt-text status` shows what is waiting and sends nothing.

= Where do I find images without alt text? =

Open the Media Library, switch to the list view and choose "Missing alt text" in the filter. The number on the dashboard leads there, too.

= Why did a suggestion go to review? =

For example because the model was not sure, the text was too long, it contained a prohibited term, or the image or your settings changed meanwhile. The list shows the reason.

= Does it work on multisite? =

Yes. Each site has its own approval, settings, limits and queue. Network activation does not approve anything for any site.

= What happens when I delete the plugin? =

Your alt text always stays. Settings, history, the log and marks stay too, unless you choose otherwise in the settings.

= Where do I get support? =

Use the [support page](https://www.braintum.com/support/) or write to support@braintum.com. The Support tab of the plugin has both, and technical details you can copy into your message.

== Screenshots ==

1. Dashboard with the coverage of your library and the next step.
2. Media Library with the alt text column and the filter for missing alt text.
3. Generate button on the edit screen of an image.
4. Settings, grouped by topic.
5. Review list with editable suggestions.
6. Log with every request, tokens used and estimated cost.

== External services ==

This plugin sends data to the AI provider that an administrator chooses and approves. It is needed to write the text. Without approval, the plugin sends nothing. The plugin author does not receive any data.

**What is sent:** a reduced copy of the image without camera and location data, the language, and the business information, instructions and terms from your settings. The title of the image is sent only if you switch this on. Your provider plugin adds your access key.

**When:** when a new image is processed, if you switched on new uploads; during a library run you started; when someone asks for a suggestion; when you approve a provider or refresh the list of models, which sends no image. To write a text, the list of models can also be requested, without an image.

**How to stop:** withdraw the approval under Media > Brain Alt Text > Settings.

The connection itself is made by the provider plugin you install. These are the official ones:

* [AI Provider for OpenAI](https://wordpress.org/plugins/ai-provider-for-openai/) sends to api.openai.com: [terms](https://openai.com/policies/services-agreement/), [privacy policy](https://openai.com/policies/privacy-policy/), [data in the API](https://platform.openai.com/docs/guides/your-data).
* [AI Provider for Anthropic](https://wordpress.org/plugins/ai-provider-for-anthropic/) sends to api.anthropic.com: [terms](https://www.anthropic.com/legal/commercial-terms), [privacy policy](https://www.anthropic.com/legal/privacy).
* [AI Provider for Google](https://wordpress.org/plugins/ai-provider-for-google/) sends to generativelanguage.googleapis.com: [terms](https://ai.google.dev/gemini-api/terms), [privacy policy](https://policies.google.com/privacy).

If you use another provider, read its terms and privacy policy before you approve it.

== Changelog ==

= 1.0.0 =
* First release.
