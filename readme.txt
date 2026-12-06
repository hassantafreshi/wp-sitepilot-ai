=== WhiteStudio AI Site Assistant ===
Contributors: hassantafreshi, whitestudio
Tags: ai, forms, form-builder, voice, email
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI assistant for your site that proposes, never publishes: every form, draft and product is previewed and approved by a human first.

== Description ==

WhiteStudio AI Site Assistant adds an AI assistant to wp-admin. The AI proposes,
you review an exact preview, and only your approval lets the plugin write
anything. It never publishes on its own.

Everything in this first version:

* Overview screen with four tabs: Overview, Usage & Cost, Health and Activity Log.
* Setup & Connection wizard: use the AI provider connected to WordPress itself
  (WordPress 7.0+ AI Client, Settings > Connectors), pick one of fourteen AI
  provider presets, or point the Custom preset at any OpenAI-compatible
  endpoint. A key you enter is stored encrypted; test the connection and choose
  a model from the provider's live catalogue.
* Integrations screen: one place to turn each capability on or off and see
  which ones this site can actually run.
* Site Knowledge: index your published content, browse and re-index entries,
  an "Ask your knowledge base" console, unanswered questions and saved answers,
  plus Collections and Sync sources views of what is read. WordPress post types
  are the only sources in this version. Optional embeddings for semantic search.
* Answer Desk: a visitor chat widget (off until you enable it) with panel and
  full-screen modes, conversation history, a customiser for colours, icons,
  greeting and suggested questions, and a rule for which pages it appears on.
* Human handoff: a visitor can ask for a person. The request reaches an inbox
  in wp-admin, and optionally email, Telegram or WhatsApp/SMS through Twilio.
* Voice input that is transcript-first: speech becomes editable text in the
  message box and is never sent by itself.
* Store Assistant for WooCommerce: read-only store insight, plus creation of a
  single reviewed simple-product draft. Publishing, editing, bulk changes,
  orders and refunds stay unavailable.
* Content Studio: AI-drafted posts and pages with templates, an immutable
  preview, explicit approval, a history screen and CSV export. Drafts only.
* Form Studio: describe a form in text or by voice, review the exact fields
  and the masked delivery recipient, approve, and place the shortcode.
* Native AI Site Assistant Forms: text, email, tel, textarea, select, radio and
  checkbox, up to 20 fields, validated server-side and delivered by
  wp_mail(). Visitor values are never stored in posts, meta, options or logs.
* Easy Form Builder Assistant: a "Build with AI" button inside Easy Form Builder
  that creates and edits real EFB forms. Saving stays with EFB's own button.
* Usage & cost tracking per period and per context, with an optional monthly
  token budget that stops requests once it is reached.
* Activity log of plans, approvals and executions, with API keys and tokens
  redacted.
* Full right-to-left support and a complete Persian translation. The interface
  uses CSS logical properties rather than a mirrored stylesheet, and the
  visitor panel and public forms declare their own text direction.

Easy Form Builder is a separate, optional plugin. Use it for uploads,
payments, conditional logic, calculations or multi-step flows.

== What deleting the plugin removes ==

Deactivating changes nothing. Deleting the plugin from the Plugins screen runs
uninstall.php, which removes exactly this:

Database tables (dropped):

* {prefix}wsaisa_kb - the knowledge index.
* {prefix}wsaisa_chats - administrator conversations.
* {prefix}wsaisa_widget_chats - visitor conversations.
* {prefix}wsaisa_handoffs - handoff requests, including the contact
  details a visitor typed.

Options (deleted): wsaisa_settings, wsaisa_provider_key,
wsaisa_embedding_key, wsaisa_handoff_secrets,
wsaisa_wp_connector_key, wsaisa_provider_verified,
wsaisa_setup_step, wsaisa_logs, wsaisa_usage_log,
wsaisa_usage_totals, wsaisa_monthly_budget,
wsaisa_kb_gaps, wsaisa_kb_saved_answers,
wsaisa_kb_answer_cache, wsaisa_kb_version,
wsaisa_usage_period, wsaisa_usage_period_contexts,
wsaisa_usage_daily, wsaisa_usage_historical_totals,
wsaisa_usage_historical_log, wsaisa_usage_period_archive,
wsaisa_voice_usage_log, wsaisa_health_diagnostics,
wsaisa_last_diagnostics, wsaisa_handoff_inbox_schema,
wsaisa_widget_chat_schema, wsaisa_rebrand_migrated, and every
wsaisa_action_claim_* replay lock.

Anything else stored under the plugin's own wsaisa_ prefix is swept by
prefix, so an install that was migrated from the plugin's former name does not
leave rows behind.

Temporary entries (deleted): the plugin's transients - rate-limit counters,
the fifteen-minute action preview, the provider-test record and the delivery
test cooldown. They hold no personal data (callers are stored as a keyed hash,
never a raw IP address) and none of them lives longer than an hour. If your
site uses a persistent object cache, transients are held there instead of in
the options table; they are not reachable from the uninstall hook and expire on
their own.

The scheduled indexing job (wsaisa_index_post) is unscheduled.

Kept on purpose, because it is your content:

* Forms you created, as wsaisa_form posts, and their stored plan in the
  _wsaisa_form_plan post meta.
* Legacy wsaisa_entry posts, if an older version created any.
* Posts, pages and WooCommerce product drafts written through Content Studio
  or Store Assistant, and their _wsaisa_generated,
  _wsaisa_meta_description and _wsaisa_source_gap meta.
* Forms created in Easy Form Builder. They belong to that plugin.

The plugin stores no user meta and no site-wide (network) options.

== External services ==

WhiteStudio AI Site Assistant has no server of its own: it does not phone home,
collect analytics, or check a licence. It loads no remote scripts, styles or
fonts; everything the admin screens and the visitor widget need is bundled with
the plugin. It contacts an external service only for a feature you configure
and use, and nothing is sent until you choose an AI provider in
AI Site Assistant > Setup & Connection.

**1. Your AI provider (needed for every AI feature)**

You choose one of the options below. Requests are sent only when you, or a
visitor using the chat widget you enabled, use an AI feature: generating a form,
a post or a product draft; chatting with the assistant; indexing site content;
transcribing a voice recording; or pressing "Check connection" or "Refresh
models" in Setup.

What is sent each time: the plugin's own instructions (system prompt), the text
you or the visitor typed or dictated, and - for answers and indexing - the title,
text and summary of your published, public posts and pages. Password-protected
and private content is never indexed or sent. A voice recording is sent only
when its owner presses the microphone button, only to be transcribed, and is
not stored. Values visitors type into the plugin's own email forms are never
sent to any AI provider. The API key you saved is sent as the credential.

* WordPress AI (WordPress 7.0 or newer): the plugin uses the AI Client built
  into WordPress, and the request goes to whichever provider the site owner
  connected in Settings > Connectors. This plugin stores no key in this mode;
  that provider's own terms and privacy policy apply.
* OpenAI - api.openai.com. Terms: https://openai.com/policies/terms-of-use
  Privacy: https://openai.com/policies/privacy-policy
* Anthropic - api.anthropic.com. Terms:
  https://www.anthropic.com/legal/commercial-terms Privacy:
  https://www.anthropic.com/legal/privacy
* Google Gemini - generativelanguage.googleapis.com. Terms:
  https://ai.google.dev/gemini-api/terms Privacy:
  https://policies.google.com/privacy
* DeepSeek - api.deepseek.com. Terms:
  https://platform.deepseek.com/downloads/DeepSeek%20Terms%20of%20Service.html
  Privacy:
  https://platform.deepseek.com/downloads/DeepSeek%20Privacy%20Policy.html
* Alibaba Cloud Model Studio (Qwen) - dashscope-intl.aliyuncs.com or
  dashscope.aliyuncs.com. Terms:
  https://www.alibabacloud.com/help/en/legal/latest/alibaba-cloud-international-website-product-terms-of-service
  Privacy:
  https://www.alibabacloud.com/help/en/legal/latest/alibaba-cloud-international-website-privacy-policy
* Mistral AI - api.mistral.ai. Terms: https://mistral.ai/terms Privacy:
  https://mistral.ai/terms#privacy-policy
* Groq - api.groq.com. Terms: https://groq.com/terms-of-use/ Privacy:
  https://groq.com/privacy-policy/
* Perplexity - api.perplexity.ai. Terms:
  https://www.perplexity.ai/hub/legal/terms-of-service Privacy:
  https://www.perplexity.ai/hub/legal/privacy-policy
* Azure OpenAI - your own resource at <resource>.openai.azure.com. Terms:
  https://azure.microsoft.com/support/legal/ Privacy:
  https://privacy.microsoft.com/privacystatement
* OpenRouter - openrouter.ai. Terms: https://openrouter.ai/terms Privacy:
  https://openrouter.ai/privacy
* AI/ML API - api.aimlapi.com. Terms: https://aimlapi.com/terms-and-conditions
  Privacy: https://aimlapi.com/privacy-policy
* Novita AI - api.novita.ai. Terms: https://novita.ai/legal/terms-of-service
  Privacy: https://novita.ai/legal/privacy-policy
* Eden AI - api.edenai.run. Terms: https://www.edenai.co/terms Privacy:
  https://www.edenai.co/privacy-policy
* Clusy.io - api.clusy.io. Terms: https://clusy.io/terms-of-use Privacy:
  https://clusy.io/privacy-policy
* Custom - any other OpenAI-compatible endpoint whose address you enter
  yourself; that service's own terms and privacy policy apply.

**2. Embedding endpoint (optional)**

Only if you turn on semantic search in Advanced settings. The title and summary
of each published, public post or page is sent to the embedding endpoint you
entered (by default the same provider as above) to build search vectors, and
each question asked in the chat is sent to it to be matched against them. The
same provider terms listed above apply to the endpoint you choose.

**3. Telegram (optional)**

Only if you turn on Telegram handoff and enter a bot token and chat ID. When a
visitor asks for a person, the conversation they asked to hand over, the
contact details they typed, and an optional PDF copy are sent to
api.telegram.org. Terms: https://telegram.org/tos Privacy:
https://telegram.org/privacy

**4. Twilio (optional)**

Only if you turn on WhatsApp or SMS handoff and enter your Twilio account
details. When a visitor asks for a person, a short handoff message with the
contact details they typed is sent to api.twilio.com for delivery to the
numbers you configured. Terms: https://www.twilio.com/legal/tos Privacy:
https://www.twilio.com/legal/privacy

**Bundled third-party assets (no requests)**

* Plus Jakarta Sans and JetBrains Mono webfonts, SIL Open Font License 1.1,
  bundled in assets/fonts.
* Provider logos use path data from Simple Icons (https://simpleicons.org),
  CC0-1.0, bundled with the plugin. The marks remain the trademarks of their
  owners and are shown only to identify each service.

WhiteStudio AI Site Assistant is not affiliated with, or endorsed by, any of the
services above.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install its zip.
2. Activate WhiteStudio AI Site Assistant.
3. Go to AI Site Assistant > Setup & Connection and complete the four
   steps: provider, API key and connection test, model, and integrations.
4. Go to AI Site Assistant > Form Studio and type or record a form
   request.
5. Review the fields and the delivery destination, approve it, and place the
   generated shortcode in a page or post.

The visitor chat widget is off until you enable it in Answer Desk.

== Frequently Asked Questions ==

= Are form submissions stored in WordPress? =

No. AI Site Assistant validates each submission in memory, sends an email, and
discards the visitor values.

= Can I make a payment, upload, login or multi-step form? =

No. Install and use Easy Form Builder for advanced form features.

= Can AI choose the email recipient? =

No. The recipient is configured by an administrator in Advanced settings and is
shown masked in the preview.

= Can the plugin publish a post or a product by itself? =

No. Content Studio creates drafts, and WooCommerce work is limited to one
reviewed simple-product draft. Publishing is always a human action in
WordPress' own editor.

= Why is voice input unavailable? =

Voice requires browser microphone support and an AI provider compatible with
the `/audio/transcriptions` endpoint. What you dictate always arrives as
editable text; nothing is sent until you press Send.

== Changelog ==

= 0.0.1 =
* First release.
* Admin rebuilt around eight screens: Overview (with Usage & Cost, Health and
  Activity Log as tabs), Setup & Connection, Integrations, Site Knowledge,
  Answer Desk, Store Assistant, Content Studio and Form Studio.
* Visitor chat widget with panel and full-screen modes, human handoff by inbox,
  email, Telegram or Twilio, and transcript-first voice input.
* Site Knowledge with indexing, an ask console, unanswered questions and saved
  answers.
* Content Studio drafts, Form Studio forms, native email-only forms, and the
  Easy Form Builder assistant.
* Usage and cost tracking with an optional monthly token budget.
* Complete Persian translation and right-to-left layout.
* Uninstall removes the plugin's tables, options and transients and leaves your
  posts, forms and drafts in place.

Development builds before this release were numbered 1.0.1 to 1.0.4 and were
never published. Their notes are kept in RELEASE_NOTES.md.
