# دليل Postman وتسليم Sprint 1 لفريق React

هذه المجموعة توثّق الـ API الموجود حالياً في AssetFlow. ملف الاستيراد: `docs/AssetFlow_Sprint1.postman_collection.json`. جميع مسارات الكيانات تبدأ بـ `/api` دون `/v1`. المصادقة تستخدم Laravel Sanctum بنمط **SPA session cookies + CSRF**؛ لا تستخدم Bearer Token.

## 1. تجهيز البيئة المحلية

من مجلد `Backend`، ثبّت الاعتماديات واضبط ملف البيئة وفق إعداداتك المحلية:

```powershell
composer install
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
```

اضبط قاعدة البيانات في `.env`. الإعداد الافتراضي في `.env.example` هو SQLite؛ أنشئ ملف قاعدة البيانات إذا لم يكن موجوداً، أو استخدم إعداد قاعدة البيانات الذي جهّزه الفريق. شغّل migrations وseeder **على قاعدة تطوير محلية فقط**:

```powershell
php artisan migrate --seed
php artisan serve --host=localhost --port=8000
```

`DatabaseSeeder` ينشئ أو يعيد استخدام `Demo Organization` وثلاثة حسابات نشطة: `test@example.com` بدور `maintenance_manager`، و`reporter@example.com` بدور `reporter`، و`technician@example.com` بدور `technician`. كلمة المرور الأولية لجميعها `password` **للتطوير المحلي فقط**؛ لا يغيّر الـ seeder كلمات مرور الحسابات الموجودة. ينشئ أيضاً موقعاً وأصلين وخدمتين وروابطهما ومشكلتين تجريبيتين. لا ينشئ منظمة ثانية. يمكن للمدير إنشاء مستخدمين آخرين عبر `POST /api/users`. تجهيز منظمة ثانية ومديرها يحتاج إجراء تطوير محلي منفصل؛ لا توجد نقطة API لإنشاء منظمة.

إذا كان المشروع مهيأً مسبقاً، تأكد من قاعدة البيانات المستهدفة قبل تشغيل `php artisan db:seed`. يمكن إعادة تشغيل بيانات العرض المحلية دون تكرارها، لكن الـ seeder يوقف التنفيذ عند تعارض بريد أو رمز أصل مع بيانات مختلفة. لا تستخدم `migrate:fresh` على قاعدة تطوير مشتركة.

## 2. استيراد المجموعة والمتغيرات

في Postman اختر **Import → File** ثم `docs/AssetFlow_Sprint1.postman_collection.json`. افتح تبويب **Variables** للمجموعة:

قبل إرسال طلبات الكتابة، افتح **Cookies → Domains allowlist** في Postman وأضف `localhost` فقط (من دون `http://` أو رقم المنفذ). يحتاج سكربت المجموعة هذا الإذن ليقرأ `XSRF-TOKEN` وCookie الجلسة من Cookie Jar. وجودهما في **Manage Cookies** وحده لا يضمن وصول سكربت Pre-request إليهما. إذا استخدمت مضيفاً آخر، أضف اسم ذلك المضيف إلى allowlist واضبط `base_url` له باستمرار؛ لا تخلط `localhost` مع `127.0.0.1`.

| المتغير | الاستخدام |
| --- | --- |
| `base_url` | الافتراضي `http://localhost:8000`. استخدم `localhost` دائماً في كل الطلبات، وليس `127.0.0.1`. |
| `login_email`, `login_password` | املأهما محلياً لحساب الاختبار؛ القيم في الملف فارغة. استخدم Current value أو خزّن كلمة المرور كـ Secret داخل Postman إذا كان إصدارك يدعم ذلك، ولا تصدّرها. |
| `manager_email`, `manager_user_id`, `manager_organization_id`, `manager_session_cookie` | يحفظها `GET /api/me` عند تسجيل مدير. شغّله مجدداً بعد **كل تبديل حساب** حتى لا تبقى هوية المدير السابق؛ فحص self-deactivation يتطلب مطابقة جلسة المدير الحالية. |
| `user_id`, `site_id`, `asset_id`, `service_id` | تُحفظ تلقائياً من `response.data.id` عند نجاح طلبات الإنشاء فقط. |
| `created_user_id`, `user_organization_id` | تُحفظ من إنشاء User لتأكيد أن اختبارات Foreign User تستخدم المستخدم الذي أُنشئ فعلاً في المنظمة الأولى. |
| `asset_code`, `verified_asset_id`, `verified_asset_code` | يُحفظ الكود من إنشاء Asset، وتُحفظ قيم التحقق بعد نجاح `Show Asset And Linked Service`. اختبار تكرار الكود يحتاج هذه القيم. |
| `foreign_site_id`, `foreign_asset_id`, `foreign_service_id` | تُملأ يدوياً من منظمة ثانية لاختبارات العزل. |
| `verified_foreign_site_id`, `verified_foreign_asset_id`, `verified_foreign_service_id`, `foreign_organization_id` | تُحفظ بعد طلبات `Setup — Verify Foreign ... Exists` الناجحة من جلسة مدير المنظمة الثانية. لا تُدخلها يدوياً. |
| `session_cookie_name`, `verified_guest_session`, `verified_active_login_email` | الاسم الافتراضي للـ Cookie هو `laravel-session` حسب `config/session.php` و`APP_NAME=Laravel`. غيّر الاسم إذا ضبطت `SESSION_COOKIE` أو `APP_NAME` بشكل مختلف. تُحفظ علامة جلسة الضيف بعد نجاح `GET /api/me → Unauthorized — Guest`، ويحفظ Login الناجح بريد الحساب الذي ثبتت صحة بياناته قبل تعطيله. |

قد تختلف طريقة حفظ **Current value** بين إصدارات Postman. تأكد أن المتغيرات المتولدة من الإنشاء ظاهرة قبل الانتقال للطلب التالي. تجنب تصدير المجموعة بعد إدخال كلمة المرور فيها.

## 3. تسجيل الدخول عبر Sanctum

شغّل هذه الطلبات بالترتيب، مع إبقاء Cookie Jar مفعّلة:

1. `GET /sanctum/csrf-cookie` — يعيد `204` ويضع Cookie باسم `XSRF-TOKEN` إضافة إلى جلسة Laravel. لا يتطلب Login مسبقاً.
2. ضع بريد وكلمة مرور حساب التطوير في `login_email` و`login_password`، ثم شغّل `POST /login`. النجاح `200` مع `message` و`user` مباشرة، بلا غلاف `data`.
3. شغّل `GET /api/me`. النجاح `200` مع بيانات المستخدم مباشرة، وتُحفظ معرفات المدير اللازمة للسيناريوهات.
4. شغّل طلبات `/api/*` المحمية. تُرسل Postman جلسة Laravel من Cookie Jar تلقائياً. سكربت Pre-request على المجموعة يضع `Origin: http://localhost:5173` على جميع الطلبات، ويقرأ `XSRF-TOKEN` وCookie الجلسة للمضيف نفسه عبر `pm.cookies.jar().get()`. لطلبات `POST` و`PATCH` و`DELETE` يفك URL encoding ثم يضع `X-XSRF-TOKEN`. إذا لم يستطع قراءة أي من الـ Cookies، يتخطى الطلب بدلاً من إرسال Header فارغ. لا تضف `X-XSRF-TOKEN` فارغاً يدوياً إلى أي Request.
5. أخيراً شغّل `POST /logout`. النجاح `200`، وتنتهي الجلسة. ابدأ من CSRF Cookie قبل تسجيل دخول جديد.

لا تُدخل Cookie أو CSRF token يدوياً في المجموعة ولا تستخدم Authorization من نوع Bearer. يجب أن يكون المضيف واحداً طوال التسلسل؛ Cookies المضيف `localhost` لا تُرسل إلى `127.0.0.1`.

**لماذا Origin؟** `bootstrap/app.php` يفعّل Sanctum stateful API، لكن Sanctum يضيف Middleware الجلسة إلى `/api/*` فقط إذا طابق `Origin` أو `Referer` قيمة من `SANCTUM_STATEFUL_DOMAINS`. الإعداد الحالي يتضمن `localhost:5173`، و`config/cors.php` يسمح بالأصل `http://localhost:5173` مع Credentials. Postman لا يضيف هذا الرأس تلقائياً في المعتاد؛ بدونه قد يعود `/api/me` بـ `401` حتى بعد نجاح Login. احتفظ بـ `base_url=http://localhost:8000` لنفس مضيف الـ Cookies، مع Origin الخاص بواجهة React. إذا تغيّر إعداد Sanctum/CORS المحلي، عدّل Origin في سكربت المجموعة ليتطابق معه.

**401 Unauthorized:** لا توجد جلسة مصادقة صالحة لطلب محمي، أو انتهت بعد Logout. أعد CSRF Cookie ثم Login. اسم السيناريو “Guest” وحده لا يمسح جلسة المدير في Postman.

**419 CSRF / Session Error:** تأكد من إضافة `localhost` إلى **Domains allowlist**، وطلب CSRF Cookie أولاً، ومطابقة `base_url`، وتفعيل Cookie Jar، ووصول `X-XSRF-TOKEN` بقيمة غير فارغة إلى الطلب. بعد Logout أو انتهاء الجلسة، اطلب CSRF Cookie مجدداً. إذا ظهر Header فارغ بعد إعادة استيراد المجموعة، احذف أي Header محلي قديم باسم `X-XSRF-TOKEN` ثم احفظ الطلب، وشغّل CSRF Cookie من جديد. لا تطبع قيم Cookies أو التوكن في Postman Console. قد يختلف سلوك إدارة Cookies حسب إصدار Postman؛ راجع أسماء Cookies وHeaders فقط من دون مشاركة قيمها. لم يُختبر تدفق Postman فعلياً على خادم حي ضمن تسليم هذه المجموعة إلا إذا ذُكر خلاف ذلك في تقرير التنفيذ.

## 4. مسار Sprint 1 الكامل

استخدم حساب مدير نشطاً، ونفذ **Success** في هذا الترتيب:

| الخطوة | الطلب | النتيجة والمتغير |
| --- | --- | --- |
| 1 | `GET /sanctum/csrf-cookie` ثم `POST /login` | جلسة مدير نشطة. |
| 2 | `GET /api/me` | تحقق من `role=maintenance_manager` و`organization_id`. |
| 3 | `POST /api/users` | `201` ويحفظ `user_id`. |
| 4 | `POST /api/sites` | `201` ويحفظ `site_id`. |
| 5 | `POST /api/assets` | `201` ويحفظ `asset_id` و`asset_code`؛ يحتاج `site_id`. |
| 6 | `POST /api/services` | `201` ويحفظ `service_id`. |
| 7 | `POST /api/assets/{{asset_id}}/services` | `201`؛ يربط الخدمة بالأصل. |
| 8 | `GET /api/assets/{{asset_id}}` | `200`؛ تحقق من `data.site` و`data.critical_services`. |

لرؤية `409 Conflict` كرر طلب الربط **بعد نجاحه** وقبل طلب Unlink. طلب `DELETE /api/assets/{{asset_id}}/services/{{service_id}}` يعيد `204` فارغاً ويحذف الربط فقط، وليس السجلات. شغّل Logout آخر شيء.

بريد إنشاء المستخدم يستخدم `{{$guid}}` لتفادي تكرار البريد العالمي عند إعادة التشغيل؛ وكود الأصل يستخدم `{{$guid}}` لأن الكود فريد داخل المنظمة. سيناريو تكرار البريد يستخدم `manager_email` المحفوظ من `/api/me`، وتكرار كود Asset يحتاج نجاح `Show Asset And Linked Service` أولاً لتأكيد وجود الكود. سيناريوهات التعديل، تغيير الحالة، وفك الربط تغيّر البيانات؛ شغّلها بوعي وأعد الحالة يدوياً عند الحاجة. لا تشغّل **Run Collection** كاملاً بالترتيب دون إعداد الجلسات والبيانات المطلوبة لكل سيناريو.

## 5. الأدوار والعزل بين المنظمات

| المجموعة | maintenance_manager نشط | technician / reporter نشط |
| --- | --- | --- |
| `/api/me` | قراءة | قراءة |
| Users | قراءة، إنشاء، تعديل، تغيير حالة | `403` لكل العمليات |
| Sites | قراءة، إنشاء، تعديل | قراءة فقط |
| Assets | قراءة، إنشاء، تعديل | `403` لكل العمليات |
| Critical Services | قراءة، إنشاء، تعديل | قراءة فقط |
| Asset-Service Linking | ربط وفك ربط | `403` |

جميع نقاط `/api/*` تتطلب `auth:sanctum` وحالة `active`. حساب غير نشط لا يستطيع تسجيل الدخول (`422`)، وجلسة أصبحت غير نشطة تُمنع من `/api/*` (`403`). القوائم لا تعرض إلا بيانات منظمة الجلسة. استهداف سجل تابع لمنظمة أخرى يعيد `404` في طلبات Show/Update/Link/Unlink، بينما `site_id` أجنبي في إنشاء أو تعديل Asset يعيد `422` على الحقل. إنشاء Site يتجاهل `organization_id` الذي يرسله العميل؛ Users وAssets وServices يرفضون القيمة غير الفارغة (`422`). تنشأ الملكية دائماً من المدير المصادق.

المدير يستطيع تغيير دور مستخدم آخر أو كلمة مروره. تغيير دوره هو نفسه إلى دور مختلف، أو تعطيل حسابه هو نفسه، يعيد `403`. تحديث حالة المستخدم يقبل `active` و`inactive` فقط. لا توجد نقاط حذف لـ User أو Site أو Asset أو Service في Sprint 1.

## 6. اختبار Guest والأدوار والمنظمة الثانية

Postman يشترك في Cookies للمضيف نفسه، لذلك لا تعني تسمية الطلب “Guest” أنه ضيف فعلاً. لاختبار Guest: نفّذ Logout، احذف Laravel session cookie المحلية إن لزم، ثم نفّذ CSRF Cookie لإنشاء **جلسة ضيف** صالحة قبل طلبات الكتابة؛ بعدها نفّذ سيناريو Guest. إذا بقيت جلسة مدير، ستكون النتائج غير صحيحة.

لاختبارات `technician` و`reporter`: استخدم حسابي العرض اللذين ينشئهما الـ seeder، ثم Logout وLogin بالحساب المطلوب، وشغّل `/api/me` للتأكد من الدور. لإعداد جلسة **inactive** لاختبارات `/api/*`: سجّل دخول الحساب وهو نشط في Postman، ثم عطّله مدير آخر عبر متصفح أو عميل منفصل دون تغيير Cookie Jar الخاصة بـ Postman. أمّا اختبار **Validation — Inactive User** فيحتاج خطوات مختلفة: شغّل `Success — Login` بالبريد وكلمة المرور قبل التعطيل ليحفظ `verified_active_login_email`، عطّل الحساب من جلسة مدير أخرى دون تغيير كلمة مروره، ثم نفّذ Logout في Postman وامسح Cookie الجلسة، واطلب CSRF Cookie، وبعدها شغّل `GET /api/me → Unauthorized — Guest` ليحفظ `verified_guest_session`. استخدم بريد وكلمة مرور الحساب المعطّل في طلب Login؛ السكربت يرفض بريداً مختلفاً أو جلسة ضيف غير مؤكدة. بعد رد `422` يفحص أن `/api/me` يعيد `401`، ثم أعد بيانات مدير التطوير إلى متغيرات Login. لا تستخدم جلسة مدير قائمة لهذا الاختبار.

لاختبار منظمة أخرى: جهّز منظمة ومديراً آخر في بيئة التطوير المحلية، وأنشئ فيها Site وAsset وService. احتفظ بمعرفات المنظمة الأولى قبل إنشاء بيانات الثانية، لأن طلبات الإنشاء تحفظ `site_id` و`asset_id` و`service_id` من جديد. ضع معرفات الثانية في `foreign_site_id` و`foreign_asset_id` و`foreign_service_id`. سجّل دخول مدير الثانية وشغّل `/api/me`، ثم طلبات `Setup — Verify Foreign Site Exists` و`Setup — Verify Foreign Asset Exists` و`Setup — Verify Foreign Service Exists` بهذا الترتيب؛ يجب أن تعيد `200` وتحفظ علامات التحقق. بعد ذلك أعد Login كمدير الأولى وشغّل `/api/me` مجدداً قبل طلبات العزل. سكربتات Pre-request تمنع اختبارات العزل إذا كانت المعرفات فارغة أو لم تُتحقق أو إذا تطابقت المنظمتان. اختبارات Users الأجنبية تحتاج `user_id` من المنظمة الأولى مع تسجيل مدير الثانية وتشغيل `/api/me` في جلسته. هذه خطوات يدوية لأن الـ API الحالي لا يوفّر إنشاء Organizations أو تبديل حسابات تلقائياً.

لاختبار منع **self-deactivation**: سجّل دخول المدير المطلوب، شغّل `/api/me` مباشرة قبل السيناريو لتحديث `manager_user_id`، ثم شغّل `Forbidden — Self Deactivation`. يفحص Pre-request الهوية الحالية بخادم Laravel؛ عند أي اختلاف يوقف PATCH، ويبقى الطلب آمناً. لا تغيّر `user_id` لهذا السيناريو. قد تحتاج مراجعة Postman Console إذا تم تخطي الطلب بسبب فشل فحص الهوية؛ لا تحوّل الطلب يدوياً إلى PATCH قبل التأكد.

## 7. أخطاء شائعة

| الحالة | المعنى العملي |
| --- | --- |
| `401 Unauthorized` | الجلسة غير موجودة أو غير صالحة لطلب محمي. |
| `403 Forbidden` | الدور لا يملك العملية، أو الحساب أصبح inactive، أو محاولة ممنوعة على الحساب الذاتي. |
| `404 Not Found` | السجل غير موجود أو لا ينتمي إلى منظمة الجلسة؛ لا تكشف الواجهة وجود سجل أجنبي. |
| `409 Conflict` | خدمة مرتبطة بالفعل بالأصل نفسه. |
| `419 CSRF / Session Error` | Cookie أو `X-XSRF-TOKEN` مفقود/قديم أو هناك اختلاف host. |
| `422 Validation Error` | حقول ناقصة/غير صالحة، بريد أو كود مكرر، site_id أجنبي، أو بيانات Login غير مقبولة. استعمل `errors` لعرض الحقول؛ لا تربط الواجهة نصوص الرسائل حرفياً. |

## 8. ملاحظات تسليم React

- عنوان الـ API المحلي هو `http://localhost:8000`؛ المسارات النهائية للكيانات تبدأ بـ `/api` فقط. Auth عند `/login` و`/logout` و`/sanctum/csrf-cookie`.
- استجابات الكيانات المفردة هي `{ "data": { ... } }` والقوائم تبدأ بـ `{ "data": [ ... ] }`. قائمتا `GET /api/issues` و`GET /api/my-issues` تستخدمان cursor pagination وتضيفان `links` و`meta`؛ اتبع `links.next` للصفحة التالية. القوائم الأخرى بلا Pagination. `GET /api/me` مسطح وLogin/Logout يستخدمان `message`؛ `204` لا يحتوي body.
- `AssetResource` يعرض حقولاً محددة؛ `site` و`critical_services` تظهر في Show/Update/Link عندما تُحمّل العلاقات، وقد تغيب من List/Create. لا تعتمد على وجودها في كل استجابة Asset.
- استخدم Cookie-based authentication. في المتصفح: اطلب CSRF Cookie أولاً، ثم Login، وأرسل `credentials: 'include'` مع الطلبات عبر origin مختلف. اضبط CSRF header وفق طريقة Axios/fetch المستخدمة؛ `fetch` لا يضيفه تلقائياً بمجرد `credentials: 'include'`.
- إعداد `config/cors.php` الحالي يسمح بـ `http://localhost:5173` فقط ويضبط `supports_credentials=true`. `.env.example` يضع `SANCTUM_STATEFUL_DOMAINS=localhost:5173,localhost:8000`، و`SESSION_SAME_SITE=lax` و`SESSION_SECURE_COOKIE=false` و`SESSION_DOMAIN=null`. استخدم نفس المضيف `localhost` للواجهة والخلفية في التطوير؛ إذا تغيّر origin، يحتاج الفريق تعديل إعدادات البيئة/CORS لاحقاً قبل التكامل.
- أخطاء Laravel للتحقق والتفويض ليست مغلفة بـ `data`. نصوص رسائل التحقق قد تختلف؛ استند إلى status و`errors`.
