![Brain Alt Text: missing alt text, written with your AI provider](.wordpress-org/banner-1544x500.png)

# Brain Alt Text

[![CI](https://github.com/Braintum/brain-alt-text/actions/workflows/ci.yml/badge.svg)](https://github.com/Braintum/brain-alt-text/actions/workflows/ci.yml)

A WordPress plugin that writes missing alt text for the images in your Media Library. It uses the AI Client built into WordPress and the provider you connect yourself, such as OpenAI, Anthropic or Google. There is no extra account and no service in between.

**Requires** WordPress 7.0, PHP 8.3 and an API key for an AI provider. Your provider may bill each request.

![Media Library with an alt text column, a Generate button for each image and a filter for missing alt text](.wordpress-org/screenshot-2.png)

## Features

- **In the Media Library:** an alt text column, a filter for images without alt text and a bulk action.
- **On the image itself:** a Generate button below the alt text field, on the edit screen and in the media popup.
- **Whole library and new uploads:** processed in the background, with pause, resume and limits per day and minute.
- **Review:** edit, save or dismiss suggestions, one by one or several at once.
- **Your wording:** language, length, facts about your business, words to prefer and words to avoid.
- **Request log:** status, tokens and estimated cost of every request, with filters and automatic cleanup.

![Edit screen of an image with generated alt text and the buttons Generate again and Undo](.wordpress-org/screenshot-3.png)

## Privacy and control

- Nothing is sent before an administrator approves a provider, and only that provider is used.
- The provider receives a reduced copy of the image without camera and location data, plus your language and wording settings. The image title is sent only if you switch that on.
- Existing alt text is never replaced automatically.

AI can be wrong, so review the text, above all for products, labels and people. Good alt text also depends on how a page uses the image, which the plugin cannot know.

## Installation

The plugin is not in the WordPress.org directory yet. Install it from source. It needs no build step:

```bash
cd wp-content/plugins
git clone https://github.com/Braintum/brain-alt-text.git
```

1. Activate **Brain Alt Text**.
2. Under **Settings > Connectors**, install an AI provider and enter your API key.
3. Open **Media > Brain Alt Text** and follow the steps on the dashboard.

| Provider | Tested |
| --- | --- |
| OpenAI | One live request |
| Anthropic, Google | Simulated answers only, not the live services |

## Run without WP-Cron

Background work uses WP-Cron. If your site has few visits, or WP-Cron is switched off, let the server run this every minute with [WP-CLI](https://wp-cli.org/):

```cron
* * * * * wp brain-alt-text work --path=/path/to/wordpress --quiet
```

`wp brain-alt-text status` shows what is waiting and sends nothing.

## Development

```bash
composer install
composer check    # coding standards and tests
bin/build.sh      # package in dist/
```

The tests need MySQL and an existing, empty database named `brain_alt_text_tests`. **They delete all tables in it.** Set another one with `WP_TESTS_DB_NAME`, `WP_TESTS_DB_USER`, `WP_TESTS_DB_PASSWORD` and `WP_TESTS_DB_HOST`. If the plugin is not inside a WordPress installation, set `WP_CORE_DIR` to one. No test contacts a real AI provider.

Read [AGENTS.md](AGENTS.md) for the rules of the code before you change it. Notes on the AI Client are in [docs/ai-client-notes.md](docs/ai-client-notes.md), and test results and known gaps in [docs/ledger.md](docs/ledger.md).

## Support

Questions about using the plugin: [braintum.com/support](https://www.braintum.com/support/) or support@braintum.com. The Support tab of the plugin has technical details you can copy into your message.

Bug reports and ideas for the code are welcome in the [issues](https://github.com/Braintum/brain-alt-text/issues).

## License

[GPL-2.0-or-later](LICENSE)
