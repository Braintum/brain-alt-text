# WordPress AI Client: verified behavior

Checked 2026-12-25 by reading the bundled SDK of WordPress 7.0, 7.1.2 and 7.2, and by running `tests/integration/GatewayTest.php` on each. The results are the same on all three versions. No live provider was used.

| Finding | Consequence |
| --- | --- |
| `using_provider()` limits generation to one provider. | Not enough alone, see the next row. |
| `is_supported_for_text_generation()` **ignores `using_provider()`** unless a model is bound. It loops over every configured provider and lists its models. | The flow in plan section 4.2 would contact providers the site did not approve. |
| `using_model_preference()` falls back to the first suitable model when no preference matches. | Never used. |
| `using_model()` binds one model. Support check and generation then use only that model. | The gateway always binds a model from the approved provider first. |
| Listing models can send an HTTP request to the provider (the SDK caches the list for 24 hours). `isProviderConfigured()` may do so too, depending on the provider. | Consent is checked before *any* of these calls. Admin pages must not call them on load. |
| `ModelRequirements::fromPromptData()` adds the image input modality when the message has an image. | Text-only models are filtered out. |
| Each configured option (max tokens, JSON schema) becomes a hard requirement. | They are added only if the chosen model declares support. |
| Core errors carry the provider's message and an HTTP status, but no `Retry-After`. | Messages are dropped. The worker must use its own backoff. |
| The `wp_ai_client_prevent_prompt` filter runs only at the support check. | A model list request can happen before a site policy blocks the prompt. No image or text is sent. |

Request timeout: `RequestOptions::setTimeout()` through `using_request_options()`, for this request only.
