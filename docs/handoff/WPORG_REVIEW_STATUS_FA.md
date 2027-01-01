# وضعیت بررسی wordpress.org و رابطه‌اش با این شاخه (از ایمیل‌های مالک، ۱ ژانویهٔ ۲۰۲۷)

## بررسی افزونه در wordpress.org
| تاریخ | دور | چه خواستند | وضعیت در شاخهٔ ارسالی (`claude/jolly-gauss-izc1vp`) |
|---|---|---|---|
| ۳ دسامبر ۲۰۲۶ | ارسال | — | — |
| ۵ دسامبر | T1 (خودکار) | نام و اسلاگ (واژهٔ «AutoPilot» علامت تجاری Twilio)، مالکیت دامنه، **Trialware: قفل مرحله و پیام ارتقای پلن EFB در `EfbCopilotController`**، پاک‌سازی ورودی، escape کردن JSON، Google Fonts بدون رضایت، لینک‌های خراب شرایط سرویس، مستندسازی سرویس‌های بیرونی، `permission_callback` چت عمومی و پست‌های رمزدار، WordPress AI Client | مالک ۷ دسامبر پاسخ داد که همه انجام شده: نام «WhiteStudio AI Site Assistant»، اسلاگ `whitestudio-ai-site-assistant`، پیشوند `WSAISA`، حذف همهٔ قفل‌ها و پیام‌های ارتقا، فونت‌های محلی، AI Client وردپرس |
| ۱۴ دسامبر | T2 (دستی) | Trialware: کد خفتهٔ WooCommerce (تولید محتوای محصول) | مالک همان روز پاسخ داد: کد خفته و همهٔ جای‌نگهدارهای «به‌زودی/قفل» حذف شد |
| ۲۸ دسامبر | T3 (دستی) | فعال‌سازی: `HandoffInbox::ensure_schema()` و `VisitorConversationStore::ensure_schema()` بدون بررسی ساخته شدن جدول، «جاری» علامت می‌خوردند؛ بارگذاری CSS/JS فقط روی صفحه‌های خود افزونه | در شاخهٔ ارسالی `Schema::ensure()` و `create_table()` نتیجهٔ ساخت را بررسی می‌کنند؛ **پاسخ به این ایمیل در Gmail پیدا نشد** (پاسخی بعد از ۲۸ دسامبر ثبت نشده) |

## این شاخه (`claude/kind-hamilton-ihprus`) کجاست
- بر پایهٔ `master` (Release 0.0.1) با نام قدیمی AISAAutoPilot است و فقط در `dev4` ادغام شده؛ **در شاخهٔ
  ارسالی wordpress.org نیست**.
- کارهای دور QA مالک (۱۰–۱۱ نوامبر) در این شاخه: تنظیمات فرم با چت، بقیهٔ فیلدهای پالت (نشانی، کشور/
  استان/شهر، نقشه، ضبط‌کننده‌ها، پیوند، HTML، انتخاب تصویر)، هم‌گام شدن پنل EFB، مقایسهٔ تاریخ، نسخهٔ
  فایل‌ها، پرداخت. شاخهٔ ارسالی هیچ‌کدام از این‌ها را ندارد (جز یک اشاره به `conturyList` و ریدایرکت).

## اگر این کارها به شاخهٔ ارسالی منتقل شوند، این‌ها نباید بروند
رهنمود ۵ در دور اول دقیقاً همین‌ها را رد کرد و دور دوم هشدار داد تکرارش یعنی رد نهایی:
- `blocked_customize_operations()`، `pro_required_response()`، `setting_plan_message()`، متن‌های «Buy Pro /
  Free Plus»، `upgrade_url`، دکمه‌های `upgradeActions()` و فراخوانی `pro_show_efb()` در `efb-copilot.js`،
  پیشنهاد نصب افزودنی با برچسب «نیاز به Pro».
- به‌جایش همان رویکرد شاخهٔ ارسالی (`includes/Efb/EfbEdition.php`): محدودیت‌های خود EFB را رعایت کن تا
  فرمی ساخته نشود که EFB ذخیره نکند، بدون قفل کردن کار دستیار و بدون پیام فروش.
- Google Fonts در `AdminMenu` (شاخهٔ ارسالی فونت‌ها را محلی دارد).
- پیشوند و متن‌دامنه باید `WSAISA` / `whitestudio-ai-site-assistant` شوند.

## گزارش‌های کاربران EFB در انجمن wordpress.org (به پرامپت EFB اضافه شد: الف۸، الف۹)
- ۲۳ دسامبر: «Forms won't open and saving gets stuck» — EFB 4.3.1، WP 7.2، PHP 8.3.
- ۲۲ دسامبر: «Signature field does not respond to touch on mobile devices».
