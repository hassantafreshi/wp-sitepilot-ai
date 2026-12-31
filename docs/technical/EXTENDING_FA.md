# گسترش افزونه

## filterها

| filter | ورودی | کاربرد |
|---|---|---|
| `wsaisa_provider_presets` | آرایهٔ presetها | افزودن یا تغییر provider در فهرست Setup. هر preset باید `label`، `group`، `api` (`openai` یا `anthropic`)، `baseUrl`، `model`، `models`، `embeddings` و `note` داشته باشد. |
| `wsaisa_allow_insecure_provider_url` | `bool $allow`، `string $endpoint` | اجازهٔ HTTP ساده برای provider یا تبدیل گفتار در شبکهٔ خصوصی مورد اعتماد. پیش‌فرض false است. خود وردپرس نشانی محلی و پورت نامعمول را رد می‌کند؛ برای آن‌ها filterهای وردپرس `http_request_host_is_external` و `http_allowed_safe_ports` هم لازم است. |
| `wsaisa_can_index_post` | `bool $can`، `WP_Post $post` | کنار گذاشتن یک نوشته از دانش سایت و پاسخ‌ها، مثلاً وقتی افزونه‌ای آن را فقط هنگام نمایش صفحه محدود می‌کند. به‌جای بازدیدکنندهٔ واردنشده اجرا می‌شود. |
| `wsaisa_client_ip` | `string $ip` (همان `REMOTE_ADDR`) | نشانی‌ای که محدودیت نرخ بازدیدکننده را با آن می‌شناسد، برای سایت پشت پراکسی. فقط سربرگی را برگردانید که پراکسی خودتان می‌نویسد. هر چیزی جز یک IP معتبر نادیده گرفته می‌شود. |
| `wsaisa_layout_shortcodes` | آرایهٔ نام shortcodeها | افزودن shortcode چیدمانی که متن درونش برای همه دیده می‌شود. محتوای هر shortcode ناشناخته خوانده نمی‌شود. |
| `wsaisa_is_restricted_block` | `bool $restricted`، `array $block` | علامت زدن بلوکی که محتوایش فقط برای بعضی بازدیدکنندگان است |
| `wsaisa_efb_available` | `bool` | بازنویسی نتیجهٔ تشخیص EFB، مثلاً در آزمون |
| `wsaisa_efb_create_form` | پارامترهای ساخت فرم EFB | مداخله در ساخت فرم EFB |

## shortcodeها

| shortcode | کاربرد |
|---|---|
| `[wsaisa_chat]` | برای سازگاری پذیرفته می‌شود و خودش چیزی چاپ نمی‌کند؛ ویجت شناور همان صفحه، با همان دروازه‌های نمایش، یک‌بار در footer می‌آید |
| `[wsaisa_form id="123"]` | نمایش فرم بومی تأییدشده. پاسخ‌ها فقط ایمیل می‌شوند. |
| `[sitepilot_form id="123"]`، `[sitepilot_chat]` | همان دو، فقط در سایتی که دادهٔ افزونهٔ `sitepilot-ai` به این افزونه منتقل شده است |

## افزودن connector فرم

1. **قرارداد:** کلاسی بسازید که `Connectors\ConnectorInterface` را اجرا کند: `is_available()`، `get_capabilities()`، `validate_action()`، `execute_action()` و `get_health()`.
2. **ثبت:** در `Plugin::register_services()` به `ConnectorRegistry` اضافه کنید. `resolve()` connector بومی را پیش‌فرض امن نگه می‌دارد.
3. **اجرا:** `execute_action()` فقط plan معتبر را اجرا کند و خروجی مدل را مستقیم نپذیرد.
4. **آزمون:** integration آزمون و ردیف Health اضافه کنید.

## افزودن provider

- **provider سازگار با OpenAI:** یک preset با filter کافی است.
- **API ناسازگار:** کلاسی بسازید که `ProviderInterface` را اجرا کند و برای HTTP از trait `SafeHttp` استفاده کند. در `ProviderManager::build()` آن را انتخاب کنید. خطاها باید `ProviderException` با کد پایدار و بدون متن کلید باشند.

## افزودن سطح مدیریت

1. **جایگاه:** menu تازه نسازید. صفحه را به‌صورت alias در `AdminMenu::register()` و `ALIAS_OWNERS` یا به‌صورت tab در ناوبری موجود اضافه کنید.
2. **ساختار صفحه:**
   - با `Ui::page_header()` شروع کنید؛
   - از tokenهای `wsaisa-ui.css` و propertyهای منطقی استفاده کنید؛
   - هر رشته را با text domain قابل ترجمه کنید؛
   - متن JS را با `Ui::json_script()` بدهید؛
   - اسکریپت را در `SCREEN_SCRIPTS` و انتظار آن را در `tests/local_admin_assets_smoke.php` ثبت کنید.
3. **الگوهای ARCHITECTURE:** از الگوهای [ARCHITECTURE_FA.md](ARCHITECTURE_FA.md) استفاده کنید: confirm، overlay زیر `.sp-app`، نوار ذخیره، ذخیرهٔ محدود به فرم و بدون ارسال خودکار.
4. **آزمون:**
   - integration برای قرارداد رندر و ذخیره؛
   - browser check با fixture و matrix در `en_US` و `fa_IR`، در 1440 و 390 پیکسل؛
   - ترجمهٔ فارسی در PO و کامپایل MO با `scripts/compile-mo.php`.

## افزودن مسیر REST

قواعد در [REST_API_FA.md](REST_API_FA.md#افزودن-مسیر-تازه) آمده است.
