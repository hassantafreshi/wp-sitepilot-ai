# هوش مصنوعی و دانش سایت

## providerها

- **`ProviderManager::is_configured()`:** چهار شرط دارد: provider انتخاب‌شده، کلید مؤثر (از `WpConnectors::get_effective_api_key()`)، `base_url` و `model`. `missing()` می‌گوید کدام‌یک کم است و `missing_message()` متن آن را برای مدیر می‌سازد.
- **بدون انتخاب، هیچ درخواستی فرستاده نمی‌شود:** مقدار پیش‌فرض `provider` خالی است. تا مدیر در Setup سرویسی انتخاب نکند، کلیدی که در Settings → Connectors، ثابت یا متغیر محیطی `WSAISA_API_KEY` باشد به کار نمی‌رود و `make()` استثنا می‌دهد. نسخه‌های پیشین DeepSeek را هنگام فعال‌سازی ذخیره می‌کردند؛ `Settings::migrate_default_provider()` یک‌بار آن را پاک می‌کند، مگر نشانه‌ای از انتخاب مدیر باشد (کلید vault، آزمون موفق ذخیره‌شده، حالت Connector یا هر مقدار غیرپیش‌فرض). اگر DeepSeek در Setup انتخاب شده ولی کلید vault پیش از به‌روزرسانی حذف شده باشد، اثری از انتخاب نمانده و سرویس پاک می‌شود. پس هر جا هنگام پاک کردن کلیدی در Connectors یا سرور باشد، `AdminMenu::provider_notice()` در پیشخوان، «افزونه‌ها» و «به‌روزرسانی‌ها» خبر می‌دهد که امکانات هوش مصنوعی متوقف است؛ تا وقتی سرویسی انتخاب شود، کلیدی نماند یا مدیر اعلان را ببندد. در شبکه، سایتی که تنظیمی ذخیره نکرده ولی نسخهٔ پیشین در آن اجرا شده باشد (`wsaisa_handoff_inbox_schema`) هم همین بررسی را می‌گذراند.
- **جای کلید:** در حالت Connector فقط کلید Settings → Connectors به کار می‌رود و کلید vault هرگز جایگزین آن نمی‌شود. در حالت vault، اگر vault خالی باشد فقط ثابت یا متغیر محیطی `WSAISA_API_KEY` به کار می‌رود، نه کلید Connectors.
- **`ProviderManager::make()`:** provider را در `UsageCappedProvider` می‌پیچد، تا سقف مصرف پیش از هر عملیات هزینه‌دار سنجیده شود.
- **نوع provider:**
  - `OpenAiCompatibleProvider` با هر endpoint سازگار با Chat Completions کار می‌کند؛ OpenAI، Gemini، DeepSeek، Qwen، Mistral، Groq، OpenRouter و endpoint سفارشی.
  - `AnthropicProvider` با Messages API کار می‌کند.
- **پارامترهای مدل:** برای OpenAI به‌جای `max_tokens`، `max_completion_tokens` فرستاده می‌شود و مدل‌های استدلالی `temperature` نمی‌گیرند. اگر هر provider سازگار با OpenAI با 400 یا 422 یکی از این پارامترها را رد کند، همان درخواست یک بار با نام دیگر یا بدون آن تکرار می‌شود.
- **کلید ذخیره‌شده:** فقط برای همان provider و همان میزبان به کار می‌رود (`Settings::is_saved_endpoint()`). آزمون یا ذخیرهٔ provider دیگر به کلید تازه نیاز دارد. حذف کلید فرم و nonce جدا دارد و آزمون اتصال نمی‌خواهد.
- **presetها:** از `Settings::presets()` می‌آیند و با filter `wsaisa_provider_presets` قابل گسترش‌اند. هر preset این کلیدها را دارد: `label`، `group` (مستقیم یا gateway)، `api`، `baseUrl`، `model`، `models`، `embeddings`، `note` و `keyUrl`.
- **خطا:** `ProviderException` کد پایدار و امن دارد و هرگز متن کلید در آن نیست. تشخیص‌های تنظیمات این‌ها هستند: `no_api_key`، `provider_unauthorized`، `provider_payment_required`، `provider_rate_limited`، `provider_unreachable`، `model_not_found`، `invalid_config`.
- **قواعد HTTP در trait `SafeHttp`:**
  - فقط HTTPS؛ HTTP ساده فقط با filter `wsaisa_allow_insecure_provider_url` برای شبکهٔ خصوصی مورد اعتماد.
  - URL نباید نام کاربری یا گذرواژه در بخش authority داشته باشد.
  - `redirection` برابر 0 و `reject_unsafe_urls` برابر true.

## سقف مصرف

- **ذخیرهٔ مصرف:** `UsageTracker` مصرف توکن هر عملیات را با بافتش ذخیره می‌کند. افزودن مصرف زیر قفل `OptionLock` است تا درخواست‌های هم‌زمان جمع شوند، و توکن پاسخ خالی هم شمرده می‌شود. جمع دوره، مصرف روزانه، درصد سقف و هشدار آستانه را هم می‌سازد.
- **رسیدن به سقف:** وقتی `is_exhausted()` صادق است:
  - عملیات هزینه‌دار رد می‌شود؛
  - REST پاسخ 429 با `code: usage_cap_reached` می‌دهد؛
  - chip هدر «Generation paused — cap reached» نمایش می‌دهد.
- **ایندکس در سقف:** ایندکس دانش سایت در سقف، توقف قابل‌ادامه با `offset` برمی‌گرداند و ایندکس‌کننده cursor را جلو نمی‌برد.
- **reset:** `reset()` فقط دورهٔ جاری را صفر می‌کند و سقف و ماه‌های قبل می‌مانند.

## دانش سایت

### ایندکس

1. **شروع:** `ContentIndexer::process_batch()` نوشته‌ها و برگه‌ها و CPTهای منتشرشدهٔ عمومی را در دسته‌های کوچک می‌خواند. محتوایی که `content_hash` آن تغییر نکرده رد می‌شود. `PublicPosts` نوشته‌ای را که بازدیدکنندهٔ واردنشده نمی‌تواند باز کند کنار می‌گذارد و مدخل قبلی‌اش را پاک می‌کند: رمزدار یا منتشرنشده، پنهان از query بازدیدکننده ولی نه مدیر، یا قفل‌شده از دید افزونه‌های عضویتی که تابع پرسش دارند. سپس `PageProbe` پیش از ارسال متن، نشانی همان صفحه را بدون کوکی و با پارامتر امضاشدهٔ `wsaisa_page_check` باز می‌کند و فقط بخش‌هایی از متن را نگه می‌دارد که واقعاً در HTML همان صفحه هست؛ پس بخشی که افزونه‌ای فقط هنگام نمایش پنهان می‌کند به هوش مصنوعی نمی‌رسد. ریدایرکت، خطای 4xx، یا صفحه‌ای که تقریباً هیچ‌چیز از متن در آن نیست یعنی پنهان. متن دیده‌شده در `content_hash` هم اثر دارد تا با پنهان شدن یک بخش، مدخل دوباره ساخته شود. اگر سایتی که پیش‌تر صفحهٔ خودش را باز می‌کرد حالا نتواند، تا 12 ساعت پس از نخستین شکست (option `wsaisa_page_check_failing_since`) چیزی فرستاده و پاک نمی‌شود و نتیجه `error` است. پس از آن، یا اگر سایت هرگز نتوانسته باشد، فقط نتیجهٔ `PublicPosts` می‌ماند و صفحهٔ Elementor یا Beaver Builder که تنظیم نمایش شرطی دارد کنار گذاشته می‌شود؛ برای این حالت filter `wsaisa_can_index_post` هست. پاسخ‌های عمومی فقط `PublicPosts` را می‌پرسند.
2. **متن:** `PostText::extract()` متنی را که بازدیدکننده می‌بیند بدون اجرای shortcode یا بلوک پویا می‌سازد: فقط محتوای درون shortcodeهای چیدمان (`LAYOUT_SHORTCODES`) می‌ماند و محتوای هر shortcode دیگر، حتی اگر افزونه‌اش خاموش باشد، کنار می‌رود. بلوک‌های محدودکننده، بلوک یا shortcode چیدمانی که ویژگی محدودیت دارد، و الگوهای رمزدار یا پیش‌نویس هم خوانده نمی‌شوند. الگوهای همگام منتشرشده جایگزین ارجاع می‌شوند.
3. **خلاصه:** `ContentSummarizer` متن را به provider می‌فرستد و JSON ساختاریافته برمی‌گرداند: `title`، `summary`، `keywords`، `category`. نتیجه با `KnowledgeBase::upsert()` بر اساس `post_id` ذخیره می‌شود. پاسخ بدون `summary` یا ردیفی که پایگاه داده نپذیرد خطا به حساب می‌آید.
4. **embedding:** اگر `embeddings_enabled` روشن باشد (صفحه‌ها آن را وقتی `Settings::semantic_search_gap()` کمبودی مثل نبود مدل یا endpoint، یا endpoint غیر HTTPS، محلی یا با پورت نامعمول پیدا کند ذخیره نمی‌کنند و دلیل را می‌گویند)، embedding با `embedding_model` ساخته و در ستون `embedding` ذخیره می‌شود. کلید چت فقط وقتی برای embedding به کار می‌رود که میزبان هر دو یکی باشد؛ میزبان دیگر کلید جدا می‌خواهد. کلید جدا هم فقط به میزبانی فرستاده می‌شود که هنگام ذخیره‌اش تنظیم بوده است.
5. **هم‌گام ماندن:** `ContentHooks` پس از انتشار یا به‌روزرسانی، و فقط وقتی `kb_auto_index` روشن است، cron `wsaisa_index_post` را 5 ثانیه بعد زمان‌بندی می‌کند. فقط نوع‌های قابل ایندکس زمان‌بندی می‌شوند. کار ناموفق پس از 5 دقیقه، 30 دقیقه، 2 ساعت و 12 ساعت تکرار می‌شود و کاری که سقف توکن متوقفش کند یک روز صبر می‌کند. تا آن زمان مدخل قدیمی در پاسخ‌ها می‌ماند و در فهرست و Health «Pending» است (`outdated_post_ids()`). خروج از انتشار، زباله‌دان و حذف همیشه مدخل را پاک می‌کنند.
6. **بازایندکس کامل:** `/kb/truncate` فقط وقتی ایندکس را خالی می‌کند که provider تنظیم شده باشد، سقف توکن پر نباشد و آزمون اتصال موفق شود.
7. **رابط:** دانش سایت ایندکس را در مرورگر و با `/kb/index/batch` پیش می‌برد و تب باید باز بماند. صف پایدار سمت سرور هنوز وجود ندارد (T44).

### بازیابی و پاسخ

- **بازیابی:** `VectorSearch::is_ready()` وقتی embedding برای مدل فعلی باشد، رتبه‌بندی معنایی در PHP انجام می‌دهد. بردارها دسته‌دسته خوانده می‌شوند و فقط بهترین‌ها در حافظه می‌مانند. اگر embedding خاموش باشد یا هنوز بعضی مدخل‌ها برای مدل فعلی بردار نداشته باشند، `KnowledgeBase::relevant_entries()` نتیجهٔ معنایی را با مدخل‌هایی که واژه‌های پرسش را دارند و سپس با تازه‌ترین‌ها کامل می‌کند. هر مدخل پیش از استفاده دوباره با `PublicPosts` سنجیده می‌شود.
- **`ChatEngine::ask( $question, $history )`:**
  0. **پاسخ ذخیره‌شده:** برای پرسش مستقل (بدون `$history`)، `SavedAnswers::find()` پیش از هر چیز دیگر بررسی می‌شود. اگر جور باشد، متن مدیر با `status` برابر `answered`، `sources` خالی و `saved_answer` برابر `true` برمی‌گردد و `record_use()` یک استفاده می‌شمارد. هیچ درخواستی به هوش مصنوعی نمی‌رود، پس بدون provider هم کار می‌کند و از سقف مصرف کم نمی‌کند.
  1. **کش:** `KbCache` پاسخ کش‌شده را بررسی می‌کند. پاسخی که یکی از نوشته‌های پشت آن دیگر عمومی نیست به کار نمی‌رود.
  2. **بافت:** بافت شماره‌گذاری‌شده با نگاشت مرجع از `build_context_refs()` ساخته می‌شود. بافت خالی یعنی `not_found` و ثبت پرسش در `KbGaps` با دلیل `no_context`.
  3. **تصمیم:** مدل تصمیم JSON برمی‌گرداند: `answered`، `clarify` با `clarify_options`، یا `not_found`. فقط خطایی که حالت JSON می‌تواند بسازد (400، 422، یا پاسخ بدون JSON یا متن) یک بار به‌صورت متن ساده تکرار می‌شود.
  4. **منبع:** مرجع‌های واقعی به `sources` با عنوان و آدرس نگاشت می‌شوند.
  5. **ثبت کمبود:** `not_found` مدل با دلیل `model_not_found`، پاسخ خالی با `empty_answer` و پاسخ بدون منبع با `no_citation` در `KbGaps` ثبت می‌شوند.
  6. **کش پاسخ:** پاسخ موفق غیر-پیگیری در کش ذخیره می‌شود.
  7. **پیشنهاد انتقال:** اگر انتقال به انسان آماده باشد، `handoff_offer` صادق است.
- **زبان:** `SiteLanguage` زبان آغازین را با زبان سایت هم‌تراز می‌کند، و هر نوبت با زبان پرسش بازدیدکننده پاسخ می‌گیرد.

### پرسش‌های بی‌پاسخ و کش

- **`KbGaps`:** پرسش را با hash نگه می‌دارد، بدون شناسهٔ پرسنده. هر ورودی `count`، `first_seen` و `last_seen` (ISO)، `reason` و `draft_post_id` دارد. ورودی‌های قدیمی با `first` و `last` (MySQL GMT) و بدون دلیل با `normalize_entry()` در همین شکل خوانده می‌شوند و مهاجرت مخربی لازم ندارند.
- **نوشتن هم‌زمان:** `record()`، `dismiss()` و `link_draft()` از `Support\OptionLock::mutate()` استفاده می‌کنند. این تابع زیر قفل نام‌دار `GET_LOCK` ردیف option را مستقیم از پایگاه‌داده می‌خواند، نه از کش درخواست، و سپس می‌نویسد. پس پرسشی که درخواست هم‌زمان دیگری ثبت کرده از دست نمی‌رود.
- **فهرست:** `open_list( $limit, $window )` بر اساس بیشترین تکرار مرتب می‌شود. `window` یکی از `all` یا `7d` است (`last_seen` در ۷ روز گذشته). هر مورد `reason_label`، `asked_label` («Asked N times») و `draft` دارد. `draft` فقط وقتی پر است که پست هنوز هست، نشانهٔ `_wsaisa_generated` دارد و کاربر جاری `edit_post` دارد.
- **حذف:** `dismiss( $hash )` یک پرسش را کنار می‌گذارد و `clear()` همه را پاک می‌کند.

### «Write it»: پیش‌نویس برای پرسش بی‌پاسخ (T30)

1. `GET /kb/gaps` برای هر مورد `write_url` می‌سازد: `ContentStudioNavigation::write_url( $brief, $hash )`، با brief ویرایش‌پذیر «Write a help article that answers this question from a site visitor: …» به زبان مدیر و `source_gap`.
2. صفحهٔ Write با `write_source_gap()` هش را می‌خواند. اگر پرسش هنوز باز باشد، خط «Drafting an answer to: …» نشان داده می‌شود و `content-studio.js` هش را همراه `prompt` به `/content/plan` می‌فرستد. هیچ درخواستی خودکار فرستاده نمی‌شود.
3. `ContentController::plan` پیش از بررسی سقف مصرف و provider، هشِ نامعتبر یا بسته را با 400 `invalid_source_gap` رد می‌کند. `ActionStore::create()` هش معتبر را در `execution_context.source_gap` proposal نگه می‌دارد و هر مقدار دیگری را خالی می‌کند.
4. پس از تأیید، `ContentDraftExecutor` با `KbGaps::link_draft()` پیش‌نویس را به پرسش پیوند می‌دهد و meta `_wsaisa_source_gap` را می‌نویسد. کلاینت هرگز `post_id` را برای پیوند نمی‌فرستد.
5. پرسش تا «Dismiss» باز می‌ماند و در فهرست به‌جای «Write it»، «Open draft» و نشان «Draft ready» دارد.

### پاسخ‌های ذخیره‌شده (`Content\SavedAnswers`)

- **جای نگهداری:** option `wsaisa_kb_saved_answers`، حداکثر 200 پاسخ. هر پاسخ `question` (تا 300 نویسه)، `answer` (متن ساده تا 2000 نویسه)، `created`، `updated`، `hits` و `last_used` دارد. همهٔ نوشتن‌ها با `OptionLock` است.
- **کلید و جور شدن:** `SavedAnswers::key()` روی متن پرسش این کارها را انجام می‌دهد و سپس md5 می‌گیرد:
  - decode کردن entityهای HTML؛
  - کوچک کردن حروف؛
  - تبدیل رقم فارسی و عربی به لاتین، و «ي»، «ى»، «ك»، «ة»، «أ» و «إ» به شکل فارسی؛
  - حذف نشانه‌گذاری، نمادها، فاصله‌ها، نویسه‌های کنترلی و بی‌عرض (مثل نیم‌فاصله) و اعراب.

  پس «Do you ship to Canada?» با «do you ship to canada» جور می‌شود، اما «Can you ship to Canada?» جور نمی‌شود. متن رابط مدیر همین محدودیت را صریح می‌گوید.
- **ذخیره از پرسش بی‌پاسخ:** `POST /kb/answers` با `gap`، متن پرسش را از سرور می‌گیرد و پس از ذخیره آن پرسش را dismiss می‌کند.
- **ویرایش:** با `id`. اگر متن پرسش عوض شود، پاسخ به کلید تازه منتقل می‌شود و `hits` و `created` حفظ می‌شوند. اگر کلید تازه مال پاسخ دیگری باشد، 400 `duplicate_question` برمی‌گردد.
- **خطاها:** `invalid_question`، `invalid_answer`، `duplicate_question`، `saved_answers_full` و `gap_not_found`.
- **رابط (Site Knowledge › Overview):**
  - هر پرسش بی‌پاسخ دلیل، «Asked N times» یا «Draft ready»، و دکمه‌های «Write it» یا «Open draft»، «Answer it» و «Dismiss» دارد.
  - «Answer it» ویرایشگر درون‌خطی باز می‌کند. Escape آن را می‌بندد و فوکوس به دکمه برمی‌گردد. پس از ذخیره، فوکوس روی «Edit» پاسخ تازه می‌رود.
  - کارت «Saved answers» فهرست پاسخ‌ها با «Used N times»، «Edit»، «Delete» (با تأیید) و «Add an answer» را دارد.
  - فیلتر «All time» و «Last 7 days» درخواست `kb/gaps?window=` می‌فرستد.
  - هر دو کارت در حالت خالی دانش سایت هم نمایش داده می‌شوند.
- **زبان پاسخ REST:** برچسب‌های ساخت سرور (دلیل، «Asked N times» و brief) فقط وقتی به زبان مدیرند که درخواست `_locale=user` داشته باشد. WordPress این پارامتر را فقط برای درخواست JSON می‌پذیرد، پس `apiGet` در `knowledge-base.js` سرآیند `Accept: application/json` می‌فرستد.
- **آزمون‌ها:** `tests/wordpress_kb_gaps_write_it_integration.php` (19 بررسی)، `tests/Unit/UnansweredQuestionsTest.php`، و `kb_answers_browser_matrix.cjs` با `local_kb_answers_browser_fixture.php` در `en_US` و `fa_IR`، 1440 و 390 پیکسل.
- **کش پاسخ:** `KbCache` با `bump_version()` کل کش پاسخ را پس از تغییر دانش سایت باطل می‌کند.

## تبدیل گفتار

- **`VoiceTranscriber`:**
  - تبدیل کوتاه‌مدت و سازگار با Whisper با مدل `voice_model` (پیش‌فرض `whisper-1`)؛
  - اعتبارسنجی فایل و مدت؛
  - نشانی با `SafeHttp::join_endpoint()` و سربرگ کلید با `SafeHttp::key_header()` ساخته می‌شود، همان‌ها که چت و embeddings دارند؛
  - متن خالی با پاسخ 2xx یعنی سکوت: مصرف ثبت می‌شود و خطای `no_speech` برمی‌گردد؛
  - رد پیش از ارسال با `voice_unsupported` برای provider بدون تبدیل گفتار (`Settings::voice_input_supported()`) و با `usage_cap_reached` پس از تمام شدن بودجهٔ ماهانه؛
  - HTTP امن مشترک، با همان filter HTTP برای endpoint سفارشی.
- **`VoiceUsageTracker`:** فقط مدت را ثبت می‌کند. صدا و متن ذخیره نمی‌شوند.
- **مسیرهای REST:** مدیر از `/chat/voice/transcribe`، `/forms/voice/transcribe` و `/efb/voice/transcribe` استفاده می‌کند، و عموم از `/public/voice`. همه rate limit دارند.
- **اصل رابط:** متن پیاده‌شده در composer قرار می‌گیرد و کاربر ارسال می‌کند. هیچ مسیری خودکار ارسال نمی‌کند.
- **خواندن پاسخ:** با `speechSynthesis` مرورگر انجام می‌شود (`voice_responses_enabled` فقط برای دستیار Easy Form Builder و `widget.voice_auto` برای دستیار سایت). `VoiceService::synthesize()` (MP3) در هیچ مسیر REST ثبت‌شده‌ای استفاده نمی‌شود.

## تشخیص سلامت

- **`HealthDiagnostics::report()`:** هشت بررسی را از وضعیت فعلی سایت می‌سازد.
- **WP-Cron:** با `DISABLE_WP_CRON` ردیف «Limited» است، چون cron سرور هم کارها را اجرا می‌کند. فقط کاری که بیش از یک ساعت عقب افتاده باشد «Failing» است. در حالت WordPress AI، ردیف‌های کلید «Good» هستند.
- **`run()`:** تنها درخواست مجاز provider را اجرا و نتیجهٔ امن را در `wsaisa_health_diagnostics` ذخیره می‌کند.
- **جزئیات:** در مرورگر به‌صورت متن، نه HTML، اعمال می‌شوند.
