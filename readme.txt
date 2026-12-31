=== WhiteStudio AI Site Assistant ===
Contributors: hassantafreshi, whitestudio
Tags: ai, forms, form-builder, voice, email
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI assistant for your site that proposes, never publishes: every form, draft and product is previewed and approved by a human first.

== Description ==

WhiteStudio AI Site Assistant adds an AI assistant to wp-admin. The AI proposes,
you review an exact preview, and only your approval lets the plugin write
anything. It never publishes on its own.

Features:

* Overview screen with four tabs: Overview, Usage & Cost, Health and Activity Log.
* Setup & Connection wizard: use the AI provider connected to WordPress itself
  (WordPress 7.0+ AI Client, Settings > Connectors), pick one of thirteen AI
  provider presets, or point the Custom preset at any OpenAI-compatible
  endpoint. A key you enter is stored encrypted; test the connection and choose
  a model from the provider's live catalogue.
* Integrations screen: one place to turn each capability on or off and see
  which ones this site can actually run.
* Site Knowledge: index your published content, browse and re-index entries,
  an "Ask your knowledge base" console, unanswered questions and saved answers,
  plus Collections and Sync sources views of what is read. Sources are your
  published WordPress posts and pages. Optional embeddings for semantic search.
* Answer Desk: a visitor chat widget (off until you turn it on) with panel and
  full-screen modes, conversation history, a customiser for colours, icons,
  greeting and suggested questions, and a rule for which pages it appears on.
* Human handoff: a visitor can ask for a person once at least one channel -
  email, Telegram or SMS through Twilio - is ready. The request goes to the
  ready channels and is kept in an inbox in wp-admin.
* Voice input that is transcript-first: your AI provider turns the recording
  into editable text in the message box, and that text is never sent by itself.
* Store Assistant for WooCommerce: describe a product and the assistant
  proposes it; after you approve the preview it is saved as a simple-product
  draft for you to review and publish in WooCommerce. The screen also shows
  store insights (sales and orders this month, best sellers, low stock) and your
  most recent products and orders.
* Content Studio: AI-drafted posts and pages with templates, an immutable
  preview, explicit approval, a history screen and CSV export. Drafts only.
* Form Studio: describe a form in text or by voice, review the exact fields
  and the masked delivery recipient, approve, and place the shortcode.
* Native AI Site Assistant Forms: text, email, tel, textarea, select, radio and
  checkbox fields, validated server-side and delivered by wp_mail(). A sent
  submission is never stored in posts, meta, options or logs. One that could not
  be sent is kept for about ten minutes, so the visitor gets the form back filled
  in. A "Your forms" screen lists every form you created.
* Easy Form Builder Assistant: a "Build with AI" button inside Easy Form Builder
  that creates and edits real EFB forms. Saving stays with EFB's own button.
* Usage & cost tracking per period and per context. You can set your own
  optional monthly token budget; when it is used up, AI requests pause until
  the next month or until you raise or clear it. It is off by default.
* Activity log of plans, approvals and executions, with API keys and tokens
  redacted.
* Translation-ready with full right-to-left support. The interface
  uses CSS logical properties rather than a mirrored stylesheet, and the
  visitor panel and public forms declare their own text direction.

Native forms are deliberately simple email forms. For uploads, payments,
conditional logic, calculations or multi-step flows, use Easy Form Builder, a
separate plugin that the assistant can also build forms in.

== What deleting the plugin removes ==

Deactivating removes only unsent form submissions; indexing jobs that were waiting
are set aside until you activate the plugin again.
Deleting the plugin from the Plugins screen runs
uninstall.php, which removes exactly this:

Database tables (emptied and dropped; where the database user may not drop
tables, they stay behind empty):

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
wsaisa_kb_answer_cache, wsaisa_kb_version, wsaisa_index_queue,
wsaisa_page_check_failing_since,
wsaisa_usage_period, wsaisa_usage_period_contexts,
wsaisa_usage_daily, wsaisa_usage_historical_totals,
wsaisa_usage_historical_log, wsaisa_usage_period_archive,
wsaisa_voice_usage_log, wsaisa_health_diagnostics,
wsaisa_last_diagnostics, wsaisa_kb_schema, wsaisa_chats_schema,
wsaisa_handoff_inbox_schema, wsaisa_widget_chat_schema,
wsaisa_rebrand_migrated, and every wsaisa_action_claim_* replay lock.

Post meta (deleted): _wsaisa_hidden, which marks the posts and pages that visitors
cannot read, or cannot read completely, so that this text is never indexed.

Anything else stored under the plugin's own wsaisa_ prefix is swept by
prefix, so an install that was migrated from the plugin's former name does not
leave rows behind.

Temporary entries (deleted): the plugin's transients - rate-limit counters,
the fifteen-minute action preview, the provider-test record, the delivery
test cooldown, the ten-minute cache of the Store Assistant insights, the
five-minute pause between attempts to create a missing table
(wsaisa_schema_retry) and the four-minute pause after your site could not open its
own page (wsaisa_page_check_unreachable). They hold no personal data (callers are stored as a keyed
hash, never a raw IP address) and none of them lives longer than an hour. The one
exception is a form submission that could not be sent: what the visitor typed is
kept for about ten minutes and deleted as soon as it is shown to them again, or by
a scheduled job (WP-Cron) when they do not come back. If your site uses a persistent object cache, transients are held there instead of in
the options table; they are not reachable from the uninstall hook and expire on
their own.

Every scheduled job is unscheduled: the indexing jobs (wsaisa_index_post) and the
jobs that delete an unsent form submission (wsaisa_forget_form_retry). WordPress's
own list of rewrite rules is emptied, and WordPress makes it again on the next visit.

On a multisite network, all of this is removed from every site of the network.
While the plugin is network-active, deleting a single site also drops the
plugin's tables of that site.

Kept on purpose, because it is your content:

* Forms you created, as wsaisa_form posts, and their stored plan in the
  _wsaisa_form_plan post meta.
* Posts, pages and WooCommerce product drafts written through Content Studio
  or Store Assistant, and their _wsaisa_generated,
  _wsaisa_meta_description and _wsaisa_source_gap meta.
* Forms created in Easy Form Builder. They belong to that plugin.

The plugin stores no user meta and no site-wide (network) options.

== External services ==

WhiteStudio AI Site Assistant has no server of its own: it does not phone home
or collect analytics. It loads no remote scripts, styles or fonts; everything
the admin screens and the visitor widget need is bundled with the plugin. It
contacts an external service only for a feature you configure and use: nothing
is sent to an AI provider until you choose one in AI Site Assistant > Setup &
Connection, and nothing is sent to Telegram or Twilio until you turn that
handoff channel on or press "Check connection" for it, which sends only the
credentials you entered.

**1. Your AI provider (needed for every AI feature)**

You choose one of the options below. Requests are sent only when you, or a
visitor using the chat widget you enabled, use an AI feature: generating a form,
a post or a product draft; chatting with the assistant; indexing site content;
transcribing a voice recording; or pressing "Check connection" or "Refresh from
provider" in Setup or running the checks on the Health tab. While automatic
indexing is on (Site Knowledge, on by default once a provider is set up), a
post or page you publish or update is also sent in the background to be
summarised for the knowledge index; you can turn automatic indexing off.

What is sent each time: the plugin's own instructions (system prompt), the text
you or the visitor typed or dictated, the earlier messages of the same
conversation, and - for answers and indexing - the title, date, categories, text
and summary of your published, public posts and pages. When you ask the assistant to change an
Easy Form Builder form, the fields and settings of that form are sent too; when
you ask for a product draft, the names of your product categories, your store currency and
your weight unit are sent. Password-protected and private content is never indexed or
sent, nor is content the plugin can tell is hidden from visitors who are not signed in:
pages a membership plugin hides from them, and text inside its shortcodes and blocks.
To check this, your site opens its own page without signing in before the text is sent, and
sends only the text found there. If your server does not allow that, a plugin that restricts
a page or a part of it only while it is displayed may go unnoticed; keep such a page out with
the wsaisa_can_index_post filter, or set it to private or password-protected in WordPress. After you restrict a page that is already
indexed, index your content again. A voice recording is sent only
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
  https://legal.mistral.ai/terms/privacy-policy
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
* Custom - any other OpenAI-compatible endpoint whose address you enter
  yourself; that service's own terms and privacy policy apply.

**2. Embedding endpoint (optional)**

Only if you turn on semantic search in Setup or Advanced settings. The title,
summary and keywords of each published, public post or page are sent to the
embedding endpoint you entered (by default the same provider as above) to build search vectors, and
each question asked in the chat is sent to it to be matched against them. The
same provider terms listed above apply to the endpoint you choose.

**3. Telegram (optional)**

Only if you turn on Telegram handoff and enter a bot token and chat ID. When a
visitor asks for a person, a text message with your site name and address, the
time, the contact details the visitor typed and the conversation they asked to
hand over is sent to api.telegram.org for delivery to your chat. A long
conversation is split into at most three messages; the rest stays in the inbox
in wp-admin. Pressing
"Check connection" sends the bot token to api.telegram.org to confirm it, also
while the handoff is turned off; no visitor data is sent then. Terms: https://telegram.org/tos Privacy:
https://telegram.org/privacy

**4. Twilio (optional)**

Only if you turn on SMS handoff and enter your Twilio account details. When a
visitor asks for a person, one short text message is sent to api.twilio.com for
delivery to the number you configured. It holds your site name, the contact
details the visitor typed, the start of their last question and where to read
the rest. The full conversation is not sent to Twilio. Pressing "Check connection" sends your Account SID and
Auth Token to api.twilio.com to confirm them, also while the handoff is turned
off; no visitor data is sent then.
Terms: https://www.twilio.com/legal/tos Privacy:
https://www.twilio.com/legal/privacy

**5. The visitor's browser (spoken replies)**

If you turn on spoken replies for the chat widget, answers are read aloud with
the speech voices of the visitor's own browser (the Web Speech API). Replies you
have read aloud in wp-admin use your browser in the same way. The plugin
sends nothing for this itself; some browsers use their vendor's online voices,
in which case that browser vendor's terms apply.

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
   steps: Connection, AI service, Key & model, and Integrations.
4. Go to AI Site Assistant > Form Studio and type or record a form
   request.
5. Review the fields and the delivery destination, approve it, and place the
   generated shortcode in a page or post.

The visitor chat widget is off until you turn on Answer Desk, either in the last
Setup step or in AI Site Assistant > Integrations.

== Frequently Asked Questions ==

= Are form submissions stored in WordPress? =

No. AI Site Assistant validates each submission in memory, sends an email, and
discards the visitor values. If a submission could not be sent, what the visitor
typed is kept for about ten minutes so the form can be shown again filled in, and it
is deleted as soon as it is shown.

= My site is behind a proxy, and visitors are told to wait although they asked nothing. What can I do? =

The limits on questions and forms count each visitor by IP address. Behind a proxy or
load balancer that hides it, all visitors look like one; Health then shows a "Visitor
addresses" note. The best solution is that your host restores the visitor's address
(REMOTE_ADDR) in the web server. If that is not possible, tell the plugin which header
your own proxy sets, for example in a small plugin of your own:

`add_filter( 'wsaisa_client_ip', fn( $ip ) => $_SERVER['HTTP_X_REAL_IP'] ?? $ip );`

Use only a header that your proxy always overwrites; otherwise a visitor can send it
and get around the limits. A value that is not one valid IP address is ignored.

= Can I make a payment, upload, login or multi-step form? =

Native forms are simple email forms by design. For those features, install
Easy Form Builder (a separate plugin); the assistant can build forms in it.

= Can AI choose the email recipient? =

No. The recipient is configured by an administrator in Advanced settings and is
shown masked in the preview.

= Can the plugin publish a post or a product by itself? =

No. Content Studio saves posts and pages as drafts, and Store Assistant saves
each product you approve as a draft. Publishing is always your own action in
WordPress or WooCommerce.

= What does voice input need? =

A browser with microphone access and an AI provider that offers the
`/audio/transcriptions` endpoint. The recording is sent to that provider to be
transcribed and is not stored. The text arrives in the message box, where you can
edit it; it is not sent as a message until you press Send.

== Changelog ==

= 0.0.1 =
* First release.
* Admin rebuilt around eight screens: Overview (with Usage & Cost, Health and
  Activity Log as tabs), Setup & Connection, Integrations, Site Knowledge,
  Answer Desk, Store Assistant, Content Studio and Form Studio.
* Visitor chat widget with panel and full-screen modes, human handoff by email,
  Telegram or SMS through Twilio with an inbox in wp-admin, and transcript-first
  voice input.
* Site Knowledge with indexing, an ask console, unanswered questions and saved
  answers.
* Content Studio drafts, Form Studio forms, native email-only forms, and the
  Easy Form Builder assistant.
* Store Assistant: reviewed simple-product drafts, store insights and recent
  orders.
* Usage and cost tracking with an optional monthly token budget.
* Translation-ready, with a right-to-left layout.
* Uninstall removes the plugin's tables, options and transients and leaves your
  posts, forms and drafts in place.
