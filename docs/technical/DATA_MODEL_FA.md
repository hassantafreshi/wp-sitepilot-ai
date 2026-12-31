# مدل داده

همهٔ نام‌ها پیشوند `wsaisa_` دارند و منجمد هستند. نام option یا جدولی را تغییر ندهید. داده‌ای که بعد از تغییر نام افزونه آمده از `sitepilot-ai` منتقل شده است (`RebrandMigrator`).

## optionها

### تنظیمات و اسرار

| option | محتوا | نکته |
|---|---|---|
| `wsaisa_settings` | تنظیمات عمومی (`Settings::defaults()`) و زیرآرایهٔ `widget` (`Settings::widget_defaults()`) | `Settings::all()` کلیدهای اسرار handoff را از `widget` حذف می‌کند. `Settings::update()` کلیدهای ارسال‌شده را روی مقدار موجود ادغام می‌کند. |
| `wsaisa_provider_key` | کلید provider، رمزشده با `KeyVault` | فقط جایگزین یا حذف می‌شود و هرگز خوانده و نمایش داده نمی‌شود. |
| `wsaisa_embedding_key` | کلید جدای embeddings، رمزشده | اختیاری است. خالی یعنی استفاده از کلید اصلی، فقط اگر نشانی embeddings روی همان میزبان provider باشد. میزبان زمان ذخیره در `embedding_key_host` داخل `wsaisa_settings` می‌ماند و کلید برای میزبان دیگری به کار نمی‌رود. |
| `wsaisa_handoff_secrets` | توکن Telegram، SID و توکن Twilio | جدا از تنظیمات عمومی نگهداری می‌شوند. |
| `wsaisa_wp_connector_key` | جایگاه کلید در Connectors API وردپرس 7 | با `key_management = wp_connectors` |
| `wsaisa_provider_verified` | زمان آخرین آزمون موفق همان پیکربندی ذخیره‌شده | با تغییر provider، endpoint، مدل، کلید یا روش نگهداری پاک می‌شود. |

کلیدهای مهم `wsaisa_settings`:

- **provider:** `provider` (خالی یعنی هنوز انتخاب نشده)، `base_url`، `model`، `temperature`، `key_management`، `provider_revision` (نشانهٔ اجرای `migrate_default_provider()`)، `provider_cleared` (فقط وقتی همان تابع سرویس را پاک کرده و کلیدی وجود داشته است؛ با بستن اعلان `false` می‌شود)
- **embeddings:** `embeddings_enabled`، `embedding_model`، `embedding_base_url`
- **صدا:** `voice_model`، `voice_responses_enabled`
- **دستیار عمومی:** `public_assistant_enabled`
- **فرم‌ها:** `prefer_efb`، `default_form_status`، `form_notification_email`
- **دانش سایت:** `kb_auto_index`
- **سوئیچ قابلیت‌ها:** `form_composer_enabled`، `content_studio_enabled`، `efb_copilot_enabled`
- **WooCommerce:** زیرآرایهٔ `woocommerce`

کلیدهای مهم `widget`:

- **نمایش:** `enabled` (کلید روشن و خاموش در برگهٔ Widget)، و قاعده‌های صفحه که کارت «Pages where the chat appears» در تنظیمات پیشرفتهٔ ویجت می‌نویسد:
  - `widget_visibility`: `all` (پیش‌فرض، همه‌جا) یا `exclude` (همه‌جا جز موارد انتخاب‌شده). در حالت `all` قاعده‌ها نگه داشته می‌شوند ولی اثری ندارند.
  - `exclude_types`: slug نوع‌های عمومی (بدون `attachment`)؛ گفت‌وگو در هر مورد تکی آن نوع و در بایگانی همان نوع پنهان است.
  - `exclude_cats`: شناسهٔ دسته‌های `category`؛ در نوشته‌های آن دسته و در صفحهٔ خود دسته پنهان است.
  - `exclude_ids`: شناسهٔ برگه، نوشته یا محصول، حداکثر 200 (`Settings::WIDGET_EXCLUDE_IDS_MAX`)؛ فقط با شیء `WP_Post` صفحهٔ جاری مقایسه می‌شود، پس شناسهٔ یک دسته هرگز با آن اشتباه نمی‌شود.
  - `exclude_pages` و `widget_exclude_ids` (کلید قدیمی خواننده، بیرون از پیش‌فرض‌ها) فقط خوانده می‌شوند: `Settings::widget_exclusions()` هر سه کلید شناسه را یکی می‌کند. ذخیرهٔ کارت همه را در `exclude_ids` می‌نویسد و آن دو را خالی می‌کند تا موردی که مدیر حذف کرد برنگردد.
  - ورودی‌ها در ذخیره اعتبارسنجی می‌شوند: نوع ثبت‌شده، دستهٔ موجود، و مورد موجودِ بیرون از سطل زباله با صفحهٔ عمومی. `Settings::positive_id()` عدد منفی یا آرایه را صفر می‌کند (برخلاف `absint()` که ‎-3 را 3 می‌کرد). کد کوتاه `[wsaisa_chat]` از همین قاعده‌ها پیروی می‌کند.
- **ظاهر:** `position`، `theme`، `color`، `custom_colors`، `colors`، `icons`، `panel_radius` (پیش‌فرض 20)، `msg_radius`، `bubble_radius`، `window_width` و `window_height` (پیش‌فرض 392 و 624، بدون UI)
- **متن:** `title`، `subtitle`، `greeting`، `suggestions`. پیش‌فرض‌ها انگلیسی ذخیره می‌شوند و `Settings::widget_copy()` آن‌ها را به زبان جاری نمایش می‌دهد.
- **رفتار:** `auto_open` (ثانیه، پیش‌فرض 0 یعنی هرگز؛ سقف 120)
- **صدا:** `voice_enabled`، `voice_auto` (پیش‌فرض `false` از T08)
- **بازبینی پیش‌فرض‌ها:** `defaults_revision` (عدد صحیح، اکنون 2). `Settings::migrate_widget_defaults()` در boot فقط وقتی این نشان کمتر از 2 است مقدارهای قدیمیِ انتخاب‌نشده را جابه‌جا می‌کند: `auto_open` 5 به 0، `window_width` 380 به 392 و `window_height` 550 به 624. option تازه‌ای نمی‌سازد؛ حذف در uninstall همراه خود `wsaisa_settings` است.
- **ثبت گفت‌وگو:** `conversation_logging_enabled`، `conversation_notice`
- **انتقال به انسان:** `handoff_enabled`، `handoff_text`، `handoff_hook`، `handoff_email_*` (`handoff_email_enabled` در نصب تازه خاموش است)، `handoff_telegram_*`، `handoff_twilio_*`، `handoff_fields` (کلیدهای `name`، `email`، `phone`، `website` با مقدار `off`، `optional` یا `required`؛ پیش‌فرض همه `off`)
- **کلیدهای بازنشسته (F-12، ۲۰۲۶-۰۹-۱۸):** دوازده کلید از طرح نخست ویجت در `Settings::WIDGET_RETIRED_DEFAULTS` جمع شده‌اند. هیچ کدی آن‌ها را نمی‌خواند و هیچ فرمی نمی‌نویسد؛ فقط چون `Settings::update()` روی هر سایتی که یک‌بار ذخیره کرده آن‌ها را نوشته است، در پیش‌فرض‌ها می‌مانند و با خود `wsaisa_settings` در uninstall حذف می‌شوند. به آن‌ها سیم‌کشی نشود: شش تای اول کار یک کنترل زنده را تکرار می‌کنند و دو کنترل برای یک کار مدیر را گیج می‌کند.

  | کلید بازنشسته | کنترل زنده‌ای که همین کار را می‌کند |
  |---|---|
  | `btn_color` | `colors.bubble` (رنگ Floating button) یا رنگ برند `color` |
  | `btn_icon` | `icons.float` (Floating button icon) |
  | `btn_shape` | `bubble_radius` (Button shape: Circle 30، Rounded 16، Square 6) |
  | `window_border_radius` | `panel_radius` (Panel corners) |
  | `window_accent_color` | `color` (رنگ برند) |
  | `window_header_color` | `colors.head_from` و `colors.head_to` |
  | `btn_size` | ندارد؛ اندازهٔ دکمه ثابت 62px (`--spw-bubble-size`) با ناحیهٔ لمس کافی |
  | `btn_animation` | ندارد؛ حلقهٔ launcher ثابت است و زیر `prefers-reduced-motion` خاموش می‌شود |
  | `btn_offset_x`، `btn_offset_y` | ندارد؛ فاصله از لبه ثابت 26px با احترام به `safe-area-inset` |
  | `window_font_size` | ندارد؛ پنل از stack فونت سیستم و اندازه‌های موکاپ پیروی می‌کند |
  | `window_shadow` | ندارد؛ سایهٔ پنل ثابت موکاپ است |

  اگر روزی «فاصله از لبه» یا «اندازهٔ دکمه» لازم شد، قابلیت تازه با کلید تازه، UI و آزمون ساخته شود، نه با زنده کردن این کلیدها: مقدارهای ذخیره‌شده‌شان (مثلاً 20px) را کسی انتخاب نکرده است، همان تله‌ای که `auto_open` در D-25 داشت.

### مصرف

| option | محتوا |
|---|---|
| `wsaisa_usage_log`، `wsaisa_usage_totals` | رکوردها و جمع دورهٔ جاری |
| `wsaisa_monthly_budget` | سقف ماهانهٔ توکن (0 یعنی نامحدود) |
| `wsaisa_usage_period`، `wsaisa_usage_period_contexts` | دورهٔ جاری و بافت عملیات |
| `wsaisa_usage_daily` | مصرف روزانه برای نمودار هفت روز |
| `wsaisa_usage_historical_totals`، `wsaisa_usage_historical_log`، `wsaisa_usage_period_archive` | بایگانی دوره‌های قبل |
| `wsaisa_voice_usage_log` | فقط مدت تبدیل گفتار. صدا و متن ذخیره نمی‌شوند. |

### دانش سایت، لاگ و سلامت

| option | محتوا |
|---|---|
| `wsaisa_kb_gaps` | پرسش‌های بی‌پاسخ به تفکیک hash: `question`، `language`، `count`، `first_seen`، `last_seen` (ISO)، `status`، `reason` (`no_context`، `model_not_found`، `empty_answer`، `no_citation` یا خالی)، `draft_post_id`. ورودی‌های قدیمی `first` و `last` دارند. پرسنده ثبت نمی‌شود. نوشتن با `OptionLock`. |
| `wsaisa_kb_saved_answers` | پاسخ‌های ذخیره‌شدهٔ مدیر به تفکیک `SavedAnswers::key()`: `question`، `answer`، `created`، `updated`، `hits`، `last_used`. حداکثر 200. نوشتن با `OptionLock`. |
| `wsaisa_kb_answer_cache` | کش پاسخ `ChatEngine`. با تغییر نسخهٔ دانش سایت باطل می‌شود. |
| `wsaisa_page_check_failing_since` | `0` یعنی سایت آخرین بار توانسته صفحهٔ خودش را مثل بازدیدکننده باز کند؛ وگرنه زمان نخستین شکست پس از آن. نبودنش یعنی هرگز نتوانسته است. |
| `wsaisa_rebrand_migrated` | زمان پایان مهاجرت از نام قدیمی؛ در سایتی که افزونهٔ قدیمی اجرا شده بود با `sitepilot-ai ` شروع می‌شود و shortcodeهای قدیمی را فعال نگه می‌دارد. |
| `wsaisa_logs` | حداکثر 200 رویداد. نوشتن زیر قفل `GET_LOCK` است و متن از `Redactor` می‌گذرد. |
| `wsaisa_health_diagnostics` | نتیجهٔ امن آخرین اجرای Health |
| `wsaisa_kb_schema`، `wsaisa_chats_schema`، `wsaisa_widget_chat_schema`، `wsaisa_handoff_inbox_schema` | نسخهٔ schema هر جدول. `Schema::ensure()` آن را فقط وقتی ثبت می‌کند که جدول با همهٔ ستون‌ها در پایگاه داده دیده شده باشد؛ تا آن زمان `is_ready()` برابر false است و کلاس جدول هیچ پرس‌وجویی نمی‌فرستد |
| `wsaisa_rebrand_migrated` | نشانهٔ پایان مهاجرت نام |

## transientها

| کلید | عمر | کاربرد |
|---|---|---|
| پیشنهاد `ActionStore` | 900 ثانیه | plan اعتبارسنجی‌شدهٔ منتظر تأیید، مخصوص کاربر سازنده. قفل claim به‌صورت option غیر-autoload یک روز می‌ماند تا از تکرار جلوگیری کند. |
| `wsaisa_provider_test_*` | 15 دقیقه | آزمون موفق ذخیره‌نشده، مخصوص همان مدیر. کلید خام فقط در HMAC به کار می‌رود. |
| `wsaisa_rate_<scope>_<hmac>` | تا پایان پنجرهٔ هر scope | شمارندهٔ rate limit به شکل `array( 'count' => …, 'reset' => … )`. فرم عمومی scope `form_<form>` دارد. شناسهٔ فرستنده فقط به‌صورت HMAC از IP ذخیره می‌شود، نه IP خام. |
| `wsaisa_schema_retry` | 300 ثانیه | ساخت جدولی تازه رد شده است؛ تا پایان این مدت دوباره تلاش نمی‌شود |
| `wsaisa_page_check_unreachable` | 240 ثانیه | شمار درخواست‌های پیاپی سایت به صفحهٔ خودش که نرسیده‌اند؛ تا پایان این مدت ایندکس دوباره منتظر آن نمی‌ماند |
| `wsaisa_form_delivery_test_<user>` | 300 ثانیه | فاصلهٔ بین دو «آزمون تحویل ایمیل» در صفحهٔ فرم‌های بومی |
| `wsaisa_form_retry_<sha256>` | 600 ثانیه | نوشته‌های بازدیدکننده در فرمی که فرستاده نشد، تا دوباره در فرم نشان داده شوند. **دادهٔ شخصی دارد.** با نخستین نمایش پاک می‌شود؛ اگر بازدیدکننده برنگردد، رویداد cron `wsaisa_forget_form_retry` پس از حدود ده دقیقه آن را پاک می‌کند. اگر رویداد زمان‌بندی نشود، چیزی نگه داشته نمی‌شود. کلید، هش توکن تصادفی cookie `wsaisa_form_retry` است (HttpOnly، SameSite=Lax). هر فرستنده حداکثر ۱۰ مورد در این مدت دارد (`wsaisa_rate_form_retry_*`). |

## جدول‌ها

| جدول | ستون‌ها | کاربرد |
|---|---|---|
| `{prefix}wsaisa_kb` | `id`، `post_id` (یکتا)، `post_type`، `title`، `summary`، `keywords`، `category`، `content_type`، `embedding` (LONGTEXT)، `embedding_model`، `content_hash`، `status`، `token_count`، `indexed_at`، `updated_at` | مدخل‌های دانش سایت. `KnowledgeBase::ensure_schema()` ستون‌های تازه را با `dbDelta` اضافه می‌کند. |
| `{prefix}wsaisa_chats` | `id`، `user_id`، `title`، `messages` (JSON)، `message_count`، `created_at`، `updated_at` | گفت‌وگوهای کنسول مدیر. هر خواندن و حذف به کاربر جاری محدود است. |
| `{prefix}wsaisa_widget_chats` | `id`، `session_token` (یکتا)، `messages`، `message_count`، `created_at`، `updated_at` | فقط وقتی ثبت گفت‌وگوی ویجت روشن است. |
| `{prefix}wsaisa_handoffs` | `id`، `status`، `visitor_name`، `visitor_email`، `visitor_phone`، `visitor_website`، `messages`، `created_at`، `updated_at`، `archived_at` (NULL تا بایگانی) | صندوق انتقال. وضعیت‌ها در `HandoffInbox::STATUSES`. schema نسخهٔ 3 از ۲۰۲۶-۱۲-۳۰ (ستون‌ها همان نسخهٔ 2 هستند؛ افزایش نسخه برای وارسی دوبارهٔ سایت‌هایی است که نسخه را بدون جدول ثبت کرده بودند)؛ `ensure_schema()` ستون‌های تازه را با `dbDelta` روی جدول موجود اضافه می‌کند. |

## post typeها و actionها

| نام | نوع | کاربرد |
|---|---|---|
| `wsaisa_form` | post type | فرم بومی با plan تأییدشده و تغییرناپذیر در meta (`NativeFormConnector::META_KEY`) |
| `wsaisa_entry` | post type | ثبت می‌شود، اما مسیر فعلی ارسال فرم پاسخ را فقط ایمیل می‌کند و ذخیره نمی‌کند. |
| `_wsaisa_hidden` | post meta | نوشتهٔ منتشرشده‌ای که بازدیدکننده نمی‌تواند بخواند: `page` (خود صفحه نشان داد) یا `post` (`PublicPosts` یا تنظیم صفحه‌ساز)؛ `part` یعنی صفحه بخشی از متن را نشان نمی‌دهد. با خوانا شدن نوشته یا حذف آن پاک می‌شود. |
| `wsaisa_form_submit` | `admin_post` و `admin_post_nopriv` | ارسال فرم عمومی. اعتبارسنجی با `NativeFormSubmission` و ارسال با ایمیل. |
| `wsaisa_export_logs` | `admin_post` | خروجی CSV لاگ |
| `wsaisa_export_content_studio_history` | `admin_post` | خروجی CSV تاریخچهٔ Content Studio |
| `wsaisa_index_post` | cron تک‌رویداد، 5 ثانیه پس از ذخیره؛ پس از خطا حداکثر چهار بار دیگر با شمارهٔ تلاش در آرگومان دوم. غیرفعال‌سازی کارهای منتظر را به option `wsaisa_index_queue` می‌برد و فعال‌سازی آن‌ها را برمی‌گرداند؛ حذف افزونه هر دو را پاک می‌کند. | ایندکس یک نوشته بدون مسدود کردن درخواست ذخیره |
| `wsaisa_forget_form_retry` | cron تک‌رویداد، 600 ثانیه پس از ارسال ناموفق فرم؛ آرگومان آن نام transient است. با نمایش دوبارهٔ فرم، غیرفعال‌سازی و حذف افزونه پاک می‌شود. | حذف نوشته‌های بازدیدکننده‌ای که برنگشته است |

## حذف افزونه

`uninstall.php` تنها مسیر پاک‌سازی است؛ غیرفعال کردن افزونه فقط کارهای زمان‌بندی‌شده و فرم‌های فرستاده‌نشدهٔ منتظر (`wsaisa_form_retry_*`) را حذف می‌کند. فهرست زیر در T21 (۲۰۲۶-۰۹-۲۰) با grep کامل `add_option`، `update_option`، `set_transient`، `CREATE TABLE`، `register_post_type` و کلیدهای meta در `includes/` بازساخته شد و `tests/UninstallInventoryTest.php` آن را نگه می‌دارد.

### حذف می‌شود

| دسته | موارد |
|---|---|
| جدول‌ها | `{prefix}wsaisa_kb`، `{prefix}wsaisa_chats`، `{prefix}wsaisa_widget_chats` و `{prefix}wsaisa_handoffs` (دو تای آخر دادهٔ بازدیدکننده دارند). پیش از `DROP` با `DELETE` خالی می‌شوند، تا اگر کاربر پایگاه داده حق `DROP` نداشت دادهٔ کسی نماند. |
| تنظیمات و اسرار | `wsaisa_settings`، `wsaisa_provider_key`، `wsaisa_embedding_key`، `wsaisa_handoff_secrets`، `wsaisa_wp_connector_key`، `wsaisa_provider_verified` |
| لاگ و مصرف | `wsaisa_logs`، `wsaisa_usage_log`، `wsaisa_usage_totals`، `wsaisa_monthly_budget`، `wsaisa_usage_period`، `wsaisa_usage_period_contexts`، `wsaisa_usage_daily`، `wsaisa_usage_historical_totals`، `wsaisa_usage_historical_log`، `wsaisa_usage_period_archive`، `wsaisa_voice_usage_log` |
| دانش سایت | `wsaisa_kb_gaps`، `wsaisa_kb_saved_answers`، `wsaisa_kb_answer_cache`، `wsaisa_kb_version`، `wsaisa_index_queue`، `wsaisa_page_check_failing_since` و post meta `_wsaisa_hidden` |
| سلامت و schema | `wsaisa_health_diagnostics`، `wsaisa_kb_schema`، `wsaisa_chats_schema`، `wsaisa_handoff_inbox_schema`، `wsaisa_widget_chat_schema` |
| قدیمی | `wsaisa_setup_step` (مکان‌نمای ویزارد نسخه‌های پیشین) و `wsaisa_last_diagnostics` (مهر صفحهٔ Connections در 1.0.4) |
| مهاجرت | `wsaisa_rebrand_migrated` — عمداً پاک می‌شود تا نصب دوباره در کنار ردیف‌های قدیمی، مهاجرت را دوباره اجرا کند |
| قفل‌ها | هر `wsaisa_action_claim_*` با `DELETE ... LIKE` |
| transientها | `_transient_wsaisa_%` و `_transient_timeout_wsaisa_%` با `DELETE ... LIKE` |
| جاروی پایانی | هر ردیف باقی‌ماندهٔ `wsaisa_%` در جدول options |
| rewrite rules | option `rewrite_rules` خود وردپرس، چون buildهای پیشین قواعد `wsaisa_form` را در آن گذاشته‌اند؛ وردپرس آن را در بازدید بعدی از نو می‌سازد |
| cron | `wp_unschedule_hook( 'wsaisa_index_post' )`، چون هر رویداد شناسهٔ نوشته را به‌عنوان آرگومان دارد؛ و `wp_unschedule_hook( 'wsaisa_forget_form_retry' )` |

**چرا جاروی پایانی لازم است:** نسخه‌های پیشین می‌توانند ردیف‌های `wsaisa_*` نوشته باشند که نام‌شان در این نسخه اعلام نشده است و فهرست صریح به آن‌ها نمی‌رسد. پیشوند منجمد و مخصوص همین افزونه است، پس جارو به دادهٔ افزونهٔ دیگری نمی‌رسد.

**شبکهٔ چندسایته:** `uninstall.php` همین پاک‌سازی را برای تک‌تک سایت‌های شبکه اجرا می‌کند (`get_sites()` در دسته‌های 100تایی با `switch_to_blog()`). وقتی یک سایت از شبکه حذف می‌شود، فیلتر `wpmu_drop_tables` چهار جدول همان سایت را هم به فهرست حذف وردپرس اضافه می‌کند (`Schema::drop_with_site()`).

**انتقال از نام قدیمی:** `RebrandMigrator` فقط وقتی کار می‌کند که option امضای افزونهٔ قدیمی (`sitepilot_ai_settings`) وجود داشته باشد، و فقط نام‌های ثابت `RebrandMigrator::OPTIONS` را منتقل می‌کند؛ optionهای دیگر با پیشوند `sitepilot_` مال افزونهٔ دیگری هستند و دست نمی‌خورند. اگر پایگاه داده تغییر نام جدولی را رد کند، جدول خالی به جای آن ساخته نمی‌شود (`awaits_rename()`)، همان جدول «ساخته‌نشده» گزارش می‌شود و مهاجرت باز می‌ماند تا تلاش بعدی. کش نوشته‌هایی که نوع یا meta آن‌ها عوض شد پاک می‌شود. محتوای نوشته‌ها تغییر نمی‌کند؛ `RebrandMigrator::ran_here()` در همین سایت‌ها `[sitepilot_form]` و `[sitepilot_chat]` را هم ثبت می‌کند.

### عمداً می‌ماند

| مورد | دلیل |
|---|---|
| نوشته‌های `wsaisa_form` و meta `_wsaisa_form_plan` | فرم‌های خود مدیر |
| نوشته‌های `wsaisa_entry` | اگر نسخه‌ای قدیمی ساخته باشد؛ مسیر فعلی ارسال فرم چیزی ذخیره نمی‌کند |
| نوشته، برگه و پیش‌نویس محصول ساخته‌شده با افزونه و metaهای `_wsaisa_generated`، `_wsaisa_meta_description` و `_wsaisa_source_gap` | محتوای خود سایت |
| فرم‌های Easy Form Builder | مال آن افزونه است |

### محدودیت‌های شناخته‌شده

- افزونه **هیچ user meta و هیچ option شبکه‌ای (`update_site_option`) نمی‌نویسد**، پس چیزی برای پاک کردن در آن دو جا نیست.
- با object cache پایدار، transientها در کش می‌نشینند نه در جدول options؛ از قلاب uninstall در دسترس نیستند و خودشان حداکثر تا یک ساعت (بلندترین پنجرهٔ rate limit) منقضی می‌شوند. جز `wsaisa_form_retry_*` (حدود ۶۰۰ ثانیه)، هیچ‌کدام دادهٔ شخصی ندارند.
- افزونه `wp_cache_set`/`wp_cache_add` با کلید اختصاصی ندارد؛ تنها استفاده از object cache چند `wp_cache_delete` روی گروه `options` در `OptionLock` و `Schema` است که فقط کپی کهنهٔ خود وردپرس را می‌اندازد.
