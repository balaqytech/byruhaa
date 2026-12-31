# دليل تكامل UChat — Events وCustomers وStore

تحديث: 30 ديسمبر 2026 (إصدار 1.16.7). هذا المرجع يصف عقد الكود الجديد. نشر staging والتحقق الحي منه خطوة مستقلة.

## 1. بدء الربط

Base path: `/api/v1/integrations/uchat`. استخدموا host المعتمد لبيئة التشغيل.

```http
Authorization: Bearer <UCHAT_API_TOKEN>
X-WhatsApp-Phone: +96891234567
Accept: application/json
Content-Type: application/json
Accept-Language: ar
```

رقم `X-WhatsApp-Phone` هو هوية صاحب المحادثة الموثوقة من UChat. يطبّعه التطبيق عبر `CustomerIdentityResolver`؛ الرقم المحلي `91234567` يصبح `+96891234567`. لا ترسلوا `customer_id` أو`phone_number` لاختيار حساب آخر. الـHeader لا يغيّر حالة `phone_verified_at` ولا يُعد OTP verification.

يتيح Store طلبًا كـGuest إن لم يوجد Customer بهذا الرقم. تحتاج Account وFamily Members وBookings وEvent Interests وWallet إلى حساب؛ غيابه يعيد `409 customer_account_required`. لإنشاء حساب دون كلمة مرور عبر واتساب استخدموا `POST /account/magic-link` كما يلي؛ لا يُنشأ حساب حتى يؤكد ولي الأمر الرابط ويقبل الشروط. يبقى `POST /account` القديم متوافقًا للحسابات التقليدية.

المبالغ في UChat Responses وWebhooks أعداد صحيحة بوحدة بيسة، مع `currency`: المبلغ `15000` يعادل `15.000 OMR`. التواريخ الكاملة ISO 8601، و`birth_date` و`due_date` بصيغة `YYYY-MM-DD`.

نجاح القراءة والتعديل يعيد `200`، والإنشاء `201`، وحذف Family Member المسموح `204`، وطلب مراجعة حذف الحساب `202`. القوائم تستخدم `data` وpagination metadata؛ اقرأوا `HTTP status` قبل الوصول إلى `data`.

## 2. خريطة المسارات

كل المسارات في الجدول نسبية إلى Base path أعلاه.

| Method | Path | الغرض |
| --- | --- | --- |
| GET / POST / PATCH | `/account` | عرض حساب صاحب الهاتف، إنشاؤه تقليديًا، أوتعديل Profile |
| POST | `/account/magic-link` | طلب إرسال رابط تحقق ودخول/إنشاء حساب عبر واتساب دون إرجاع الرابط |
| GET / POST | `/account/deletion-requests` | عرض طلبات الحذف أوتقديم طلب مراجعة |
| GET / POST | `/family-members` | قائمة Family Members وإضافة عضو |
| GET / PATCH / DELETE | `/family-members/{id}` | عرض عضو تابع للحساب أوتعديله أوحذفه |
| GET | `/events` | Events المنشورة؛ يدعم `enrollment_status` و`per_page` |
| GET | `/events/{slug}` | تفاصيل Event وخطط الدفع والأسعار |
| GET / PUT / DELETE | `/event-interests` | قراءة Event Interest أوتسجيله أوالانسحاب منه |
| GET / POST | `/bookings` | قائمة Bookings الخاصة بالحساب أوإنشاء Booking |
| GET | `/bookings/{reference}` | تفاصيل Booking المملوك للحساب |
| POST | `/bookings/{reference}/payments` | بدء Checkout لـBooking أوInstallment |
| GET | `/payments` و`/payments/{reference}` | قراءة Booking Payments فقط |
| GET / POST | `/minor-profiles` | قائمة حسابات القُصّر أوفتح حساب لعضو تابع للحساب |
| POST | `/minor-profiles/{id}/activation-link` | إصدار Activation link |
| POST | `/minor-profiles/{id}/avatar` | صورة عبر `avatar_url` أو`avatar_base64` أوmultipart `avatar` |
| POST | `/minor-profiles/{id}/verification/send` و`/verification/verify` | عمليات Verification الحالية عند الحاجة |
| GET | `/minor-profiles/{id}/wallet/status` | حالة Wallet وصلاحية الإنفاق |
| POST | `/minor-profiles/{id}/wallet-spending/enable` و`/disable` | تمكين الإنفاق أوإيقافه |
| POST | `/minor-profiles/{id}/wallet/activate` و`/suspend` | تفعيل Wallet أوتعليقها |
| GET | `/wallet` و`/wallet/movements` | رصيد Wallet وحركاتها؛ أرسلوا `minor_profile_id` |
| POST | `/wallet/top-ups` | بدء شحن Wallet مع `Idempotency-Key` |
| GET | `/wallet/top-ups/{reference}` | حالة Top-up؛ أرسلوا `minor_profile_id` |
| GET | `/store/catalog` و`/store/products/{slug}` | Catalog وProduct المنشوران |
| GET | `/store/cart` | Cart صاحب الهاتف وserver quote |
| POST | `/store/cart/items` | إضافة `sku` و`quantity` و`note` الاختياري |
| PATCH / DELETE | `/store/cart/items/{sku}` | تعديل عنصر أوحذفه |
| POST | `/store/orders` | إنشاء Order؛ يحتاج `Idempotency-Key` |
| GET | `/store/orders` و`/store/orders/{reference}` | Order history والتفاصيل الخاصة بصاحب الهاتف |
| POST | `/store/orders/{reference}/payment` | بدء أوربط Checkout صالح للـOrder |

أي ID أوreference تابع لعميل آخر يعيد `404`. `minor_profile_id` يحدد حسابًا تابعًا لصاحب الهاتف، ولا يتجاوز التحقق من الملكية.

## 3. Account وFamily Members

### إنشاء Account

```http
POST /account
```

```json
{
  "name": "Mona Said",
  "email": "mona@example.com",
  "civil_id": "12345678",
  "address": "House 12",
  "wilaya": "Muscat",
  "area": "Qurum",
  "password": "<customer-chosen-password>",
  "password_confirmation": "<customer-chosen-password>"
}
```

`name` وpassword مطلوبان. Email وحقول Profile الإضافية اختيارية عند الإنشاء، لكن إتمام Profile مطلوب قبل الحجز وبعض العمليات. الـResponse لا يحتوي password.

```json
{
  "data": {
    "id": 101,
    "name": "Mona Said",
    "phone_number": "+96891234567",
    "email": "mona@example.com",
    "profile_complete": true,
    "missing_required_profile_fields": [],
    "phone_verified_at": null,
    "passwordless_only": false
  }
}
```

من الإصدار 1.16.5 يرجع الحقل المنطقي `data.passwordless_only` في استجابة الحساب. قيمته true للحساب المنشأ عبر Magic Link دون كلمة مرور، وfalse للحساب التقليدي حتى لو أصبح هاتفه موثقًا. الحقل للقراءة فقط، ولا يغيّر صلاحيات الحساب. بعد نجاح التحقق يظهر زر العودة إلى سَلَمة في واتساب برسالة عامة بلا رمز أو بيانات شخصية.

هذا مقتطف صالح من Response؛ تعاد أيضًا حقول Profile وتواريخ السجل. `GET /account` يضيف capabilities الحالية لحسابات القُصّر وWallet. استخدموا `PATCH /account` لإرسال الحقول المراد تعديلها فقط. تغيير الهاتف وpassword يتم عبر الموقع؛ حقول Verification لا تُكتب من UChat. الحساب الموجود عند الإنشاء يعيد `409 customer_already_exists`.


### الدخول أو التسجيل عبر رابط واتساب (Passwordless Magic Link)

الإصدار 1.16.4 يتيح لولي الأمر طلب رابط الدخول من صفحة `/customer/magic-link` أو من سلمة. لا يُطلب OTP أو كلمة مرور أو رقم مدني في مسار الحساب الجديد. لا يُنشأ الحساب مسبقًا؛ يفتح ولي الأمر الرابط ثم يؤكد المتابعة بنفسه. للحساب الجديد يظهر الاسم (إن أُرسل من سلمة يُعبأ مسبقًا) والموافقة على شروط الاستخدام والخصوصية. للحساب الموجود الموثق هاتفه يُسجَّل الدخول بحساب العميل نفسه. الحساب القديم الذي لم يوثّق هاتفه بعد يحتاج أولًا إلى دخوله التقليدي، ثم طلب الرابط وتأكيده في نفس متصفحه المسجل؛ لأن رقم الهاتف التاريخي لم يكن دليل ملكية. لا يمكن لسلمة أن تؤكد الرابط بدلًا من العميل أو تحصل على جلسة المتصفح.

**طلب رابط من سلمة**

```http
POST /api/v1/integrations/uchat/account/magic-link
Authorization: Bearer <UCHAT_API_TOKEN>
X-WhatsApp-Phone: +96891234567
Accept: application/json
Content-Type: application/json
```

```json
{"name":"ولي أمر تجريبي"}
```

`name` اختياري، ويُستخدم فقط كاقتراح اسم عند إنشاء الحساب بعد التحقق. لا ترسلوا الهاتف في Body، ولا `customer_id` أو `minor_profile_id` أو كلمة مرور أو رقم مدني أو بريد أو Redirect URL. اقرأوا رقم المرسل الحقيقي من metadata موثوقة لاتصال WhatsApp، وليس من الرسالة المكتوبة أو تخمين النموذج. الـHeader ليس إثبات ملكية الرقم؛ إثباتها يتم فقط بفتح الرابط وتأكيده شخصيًا.

نجاح قبول طلب الإرسال: `202 Accepted`

```json
{"data":{"status":"accepted"}}
```

لا يعيد الطلب رابطًا أو Token أو Customer ID أو بيانًا هل الحساب موجود. `202` يعني أن مسار الإرسال الخاص قبل الطلب، وليس تأكيد استلام رسالة واتساب أو إنشاء حساب. انتظروا تأكيد ولي الأمر ثم نادوا `GET /account`. إن عاد `409 customer_account_required` لم يكتمل التسجيل بعد؛ لا تطلبوا كلمة مرور أو رقمًا مدنيًا. بعد إنشاء الحساب يمكن استعمال `PUT /event-interests` كما هو، ببيانات الطالب وموافقة التواصل، دون أي حجز أو دفع. يبقى طلب الرابط للعميل الموجود بنفس Response. الأخطاء: Bearer غير صالح `401`؛ مدخلات غير صالحة `422`؛ `429 rate_limited` بحد طلب واحد للدقيقة وخمسة في الساعة لنفس الهاتف عبر الموقع والتكامل؛ `503 magic_link_unavailable` عند التعطيل أو نقص الإعدادات أو فشل قبول الإرسال. لا تستدعوا الطلب تلقائيًا دون رغبة العميل.

**Webhook خاص بتسليم الرابط — لا يمر عبر نموذج الذكاء الاصطناعي ولا مسار التقارير**

يضبط الفريق مسار HTTPS خاصًا في n8n/UChat. يرسل النظام POST مباشرة، بالـBearer المتفق عليه و`Signature` وهو HMAC-SHA256 hex للـraw JSON body بالـsecret الخاص بهذه الوظيفة. يلزم التحقق من التوقيع بمقارنة ثابتة الزمن، وBearer، و`event`، وصلاحية `expires_at` والتكرار باستخدام `delivery_id` (UUID). مثال تعليمي غير صالح للدخول:

```json
{
  "schema_version": 1,
  "delivery_id": "befc1fbc-a869-479a-8665-5f79498df016",
  "event": "customer.magic_link.requested",
  "domain": "identity",
  "occurred_at": "2026-12-29T13:00:00.000000Z",
  "customer_phone": "+96890000000",
  "data": {
    "verification": {
      "url": "https://example.invalid/customer/magic-link/confirm#EXAMPLE-NOT-A-VALID-TOKEN",
      "expires_at": "2026-12-29T13:10:00.000000Z"
    }
  }
}
```

على عدنان إرسال `data.verification.url` كاملًا، بما فيه الـfragment بعد `#`، **إلى `customer_phone` المحدد فقط** من خطوة إرسال واتساب موثوقة، دون عرضه للنموذج، أو تخزينه في سجل المحادثة المرسل للنموذج، أو تسجيل request body في n8n أو تقارير التنفيذ أو أدوات روابط تتبع. لا تستبدلوا المستلم برقم من نص المحادثة. لا تكشفوا الرابط في Response لأي Caller. استخدموا رسالة/قالب WhatsApp معتمدًا لهذا الغرض حسب إعداد القناة، وردوا `2xx` فقط بعد قبول خطوة الإرسال، دون echo للرابط. لا يرسل النظام الرابط إلى Webhook التقارير العام ولا يعيد المحاولة آليًا عند الفشل؛ اطلبوا رابطًا جديدًا بعد مهلة التكرار. الرابط صالح عشر دقائق ولمرة واحدة. GET/معاينة الرابط لا تستهلكه؛ ينقله المتصفح في POST بعد تأكيد مقصود وبـCSRF. لا تحفظوا الرابط الخام في التسجيلات أو التحليلات أو Postman.

**إعداد التشغيل (بعد نشر وتأكيد المسار الخاص مع عدنان)**

- `CUSTOMER_MAGIC_LINK_ENABLED=false` هو الافتراضي. انشروا Migration الجديدة أولًا.
- `APP_URL=https://byruhaa.com` (النطاق القانوني المعتمد للروابط؛ لا يُؤخذ Host من الطلب). يجب تفعيل secure session cookie في Production.
- `CUSTOMER_MAGIC_LINK_WEBHOOK_URL` عنوان HTTPS الخاص بوظيفة إرسال روابط WhatsApp؛ لا تربطوه تلقائيًا بعنوان التقارير.
- `CUSTOMER_MAGIC_LINK_WEBHOOK_BEARER_TOKEN` و`CUSTOMER_MAGIC_LINK_WEBHOOK_SIGNING_SECRET` قيمتان مستقلتان سرّيتان (كل منهما 32 حرفًا عشوائيًا على الأقل). ولدوها وشاركوا القيم عبر secret storage وليس في البريد، المحادثة، أو Collection.
- شغّلوا `php artisan migrate --force` و`php artisan config:cache` بعد إعداد القيم. اختبروا بقناة/رقم تجريبي مصرح به قبل تفعيل المفتاح في Production.
- بيانات الاعتماد المؤقتة تُحفظ بصيغة SHA-256 hash فقط؛ رقم الهاتف والاسم المقترح مشفران في السجل ويُنظّف السجل المنتهي بواسطة scheduler بعد يوم من انتهاء الصلاحية. لا حاجة إلى Job إضافية أو مكتبة جديدة.
- الحسابات الجديدة passwordless-only، لا تملك كلمة مرور معروفة، ولا تستخدم إعادة تعيين كلمة المرور. تغيير رقم الهاتف فيها يحتاج مسار تحقق آمن مستقل لاحقًا؛ لا يُسمح بتغييره مباشرة. يبقى دخول الموظفين والأبناء والتكاملات القائمة وPassword Login للحسابات التقليدية دون تغيير. OTP الحالي للمحفظة وحسابات الأبناء يبقى كما هو.
- لا توجد في هذه المرحلة صلاحية تسجيل Interest بدون حساب أصلًا أو منح مساعد الذكاء الصناعي صلاحية إنشاء الحساب نيابة عن رقم غير متحقق منه. لا يُعامل `X-WhatsApp-Phone` كأنه OTP أو عملية تسجيل دخول. لا تتجاوزوا ضوابط العمليات الأخرى.

### إضافة Family Member

```json
{
  "name": "Salim Said",
  "birth_date": "2014-01-01",
  "school_name": "Muscat School",
  "grade": "6",
  "relationship_to_customer": "Son"
}
```

أرسلوا هذا الـpayload إلى `POST /family-members`. يعيد Response العضو تحت `data`، بما فيه `id` و`customer_id` وحالة Minor Profile عند وجوده. حذف عضو له Minor Profile يعيد `409 minor_account_lifecycle_required` حتى تُعالج دورة حياته.

### طلب مراجعة حذف الحساب

```http
POST /account/deletion-requests
```

```json
{
  "reason": "يرجى مراجعة طلب حذف حسابي."
}
```

```json
{
  "data": {
    "id": 12,
    "status": "pending",
    "reason": "يرجى مراجعة طلب حذف حسابي.",
    "requested_at": "2026-10-29T12:00:00.000000Z",
    "reviewed_at": null
  }
}
```

النتيجة `202`. تكرار الطلب مع وجود `pending` يعيد الطلب نفسه. الحالات اللاحقة `rejected` أو`closed`؛ الأخيرة تعني إغلاق المتابعة اليدوية، ولا تؤكد حذف البيانات. يبقى الحساب فعالًا أثناء المتابعة.

## 4. Events وEvent Interests

اقرأوا `GET /events?enrollment_status=booking_open&per_page=15`، ثم `GET /events/{slug}`. القيم الممكنة لـ`enrollment_status`: `coming_soon` و`interest_open` و`booking_open` و`booking_closed`.

```json
{
  "data": {
    "id": 42,
    "slug": "winter-camp",
    "name": "Winter Camp",
    "status": "published",
    "enrollment_status": "booking_open",
    "requires_contract": true,
    "can_book": true,
    "can_express_interest": true,
    "remaining_seats": 12,
    "price_baisa": 15000,
    "currency": "OMR"
  }
}
```

### اشتراط العقد لكل فعالية (1.16.7)

الحقل `requires_contract` في قائمة وتفاصيل الفعاليات العامة وUChat، وفي `data.event` في Webhooks الخاصة بالفعاليات والحجوزات، هو `true` إذا كان العقد مطلوبًا، `false` إذا كان غير مطلوب، أو `null` إذا لم تقرر الإدارة بعد. النص الفارغ أو HTML دون نص فعلي لا يكفي عند `true`. لا يمكن فتح الحجز حتى تحدد الإدارة القيمة وتستكمل النص عند الحاجة؛ `can_book` هو المرجع النهائي لإتاحة الحجز. تبقى الفعالية في مرحلة الاهتمام إذا لم يُحسم العقد. عند الترقية تُعد الفعاليات ذات نص العقد الفعلي `true`؛ الفعاليات التي ليس لها نص تبقى `null` حتى يقرر المسؤول؛ إن كانت مفتوحة للحجز تنتقل إلى `interest_open` لتظل تستقبل الاهتمام دون الحجز، ولا تتغير العقود الموجودة.

التفاصيل تشمل `price_tiers` و`available_discounts` و`payment_plans` الفعّالة. تحققوا من `can_book` أو`can_express_interest`؛ لا تعتمدوا على السعر الظاهر وحده لحساب Checkout.

لتسجيل الاهتمام، أرسلوا موافقة التواصل الصريحة إلى `PUT /event-interests`:

```json
{
  "event_slug": "winter-camp",
  "contact_consent": true,
  "preferred_contact_channel": "whatsapp",
  "source_reference": "uchat-conversation-123"
}
```

الإنشاء يعيد `201`، والتكرار لنفس Customer وEvent يعيد `200` ونفس Interest. اقرأوه باستخدام `GET /event-interests?event_slug=winter-camp`، أو اسحبوا الاهتمام بالكامل بـ`DELETE` بالـquery نفسه؛ لسحب طالب محدد أضيفوا `student_id` من الرد. لا ترسلوا phone أوemail في payload؛ الهوية من Header.

تضيف موارد قائمة وتفاصيل الفعاليات أيضًا `event_date` (تاريخ ميلادي بصيغة `YYYY-MM-DD` أو null) و`schedule_text` (نص الموعد أو null). قد يكون التاريخ معتمدًا دون ساعة محددة؛ مثال دورة القرآن: `event_date: "2027-01-06"`، `schedule_text: "الأربعاء ٦ يناير ٢٠٢٧م (٢٧ رجب ١٤٤٨هـ)؛ من التاسعة ضحى إلى الواحدة ظهرًا."`، و`starts_at: "2027-01-06T05:00:00.000000Z"`، و`ends_at: "2027-01-06T09:00:00.000000Z"` (توقيت سلطنة عُمان 09:00–13:00). السعة 120، والتسجيل يبقى إبداء اهتمام فقط. لا تفسر التاريخ كمنتصف الليل.

من إصدار 1.16.4 يضاف `priority` (عدد صحيح من 0 إلى 1000؛ الافتراضي 0) في قائمة وتفاصيل الفعاليات العامة وUChat. الأكبر أعلى أولوية تسويقية. ترتيب القائمة تنازليًا بالأولوية ثم موعد البدء تصاعديًا ثم ID تصاعديًا مع استمرار مرشحات النشر وحالة التسجيل. لا يعني قيمة الأولوية أن الحجز مفتوح؛ تحققوا من `can_book` و`can_express_interest`. دورة القرآن تبدأ بقيمة 100 ويمكن للإدارة تعديلها.

### تسجيل الاهتمام بالطالب (Student Interest)

يظل Interest واحدًا لكل ولي أمر وفعالية. قد يحتوي على عدة طلاب، ولا ينشئ Booking أو Family Member أو Payment.
تُظهر قائمة وتفاصيل الفعاليات الحقول الجديدة `interest_requires_student` و`interest_minimum_grade` و`interest_maximum_grade` و`interest_extra_fields` (تعريفات حقول إضافية: key, label, type, required, options). القيمة الافتراضية للمدرسة 1–12؛ دورة `quran-memorization-2027` تتطلب الاسم والصف 7–12. الفعاليات القديمة تبقى متوافقة مع الطلب السابق إذا لم يُفعّل شرط الطالب.

```json
{
  "event_slug": "quran-memorization-2027",
  "contact_consent": true,
  "preferred_contact_channel": "whatsapp",
  "source_reference": "conversation-test-1",
  "student_name": "طالب تجريبي",
  "student_grade": 7,
  "additional_data": {}
}
```

ترسل كل PUT طالبًا واحدًا. الإنشاء الأول يعيد 201؛ التكرار أو إضافة أخ جديد يعيد 200 ونفس interest.id. الاسم (بعد تطبيع المسافات والحركات والحروف الكبيرة) والصف يمنعان تكرار الطالب. لتصحيح بيانات طالب، أرسل `student_id` من الرد مع الاسم والصف الصحيحين؛ لا تستخدم رقم طالب من ولي أمر أو فعالية أخرى. ترسل `additional_data` فقط بالمفاتيح التي تعلنها الفعالية. الأنواع text/select/number/checkbox؛ لا ترسل الهواتف، البريد الإلكتروني، وثائق الهوية، البيانات الصحية أو أي مفاتيح غير معرّفة. إن حُذف الحقل من PUT يبقى الجواب السابق؛ إذا أرسلت object فهو استبدال كامل للبيانات الإضافية. الصف يقبل الأرقام العربية والغربية، ويرجع integer. الطلب غير الصحيح يعيد 422 بدون حفظ جزئي.

الردود من GET/PUT/DELETE تضيف الحقلين التاليين تحت `data` إلى الحقول السابقة:

```json
{
  "student_data_revision": 2,
  "students": [
    {"id": 101, "student_name": "طالب تجريبي", "student_grade": 7, "additional_data": {}},
    {"id": 102, "student_name": "طالب آخر", "student_grade": 9, "additional_data": {}}
  ]
}
```

الحقل `student_data_revision` يبدأ من صفر للـInterest القديم ويزداد عند إضافة طالب أو تعديل بياناته أو سحبه أو إعادة تفعيل الاهتمام. لا يزيد عند تكرار نفس المدخلات. يعرض `students` الطلاب ذوي الاهتمام النشط فقط؛ يحتفظ النظام بسجل السحب للتدقيق.

### سحب طالب أو كامل الاهتمام (1.16.7)

```http
DELETE /event-interests?event_slug=quran-memorization-2027&student_id=101
```

مع `student_id` يسحب النظام هذا الطالب فقط؛ يبقى الاهتمام `interested` إن بقي طالب آخر. عند سحب آخر طالب، أو حذف الطلب بلا `student_id`، تصبح الحالة `withdrawn` وتصبح `students: []`. يعيد الطلب `200` ونفس Interest ID مع Snapshot محدث. مثال سحب الطالب 101 من طالبين:

```json
{
  "data": {
    "id": 41,
    "status": "interested",
    "student_data_revision": 3,
    "students": [{"id": 102, "student_name": "طالب آخر", "student_grade": 9, "additional_data": {}}]
  }
}
```

إعادة الطلب المطابق لا تغيّر المراجعة ولا ترسل حدثًا جديدًا. الطالب المجهول أو غير التابع لهذا الاهتمام يعيد `404`. لا يلغى الحجز أو ينشأ استرداد بواسطة DELETE؛ عند ارتباط الاهتمام بحجز بدأ أو تحوّل إليه، يعيد السحب `422`. بعد السحب الكامل، يسجّل كل `PUT` الطالب المرسل صراحة فقط، ولا يعيد أي أخ سابق تلقائيًا. يمكن إعادة إضافة الطالب بإرسال بياناته من جديد. لا تعتبر السجلات التاريخية اهتمامات نشطة.

على مستهلك Webhooks الاشتراك في `interest.created` و`interest.updated` على الرابط والتوقيع والتوكن الحاليين. كلاهما يحتوي Snapshot كاملًا للطلاب، ولا ترسل إعادة المحاولة المطابقة حدثًا جديدًا. بالنسبة إلى n8n، اربط بمفتاح `data.interest.id` واحتفظ بأعلى `student_data_revision` لمنع استبدال أحدث Snapshot بحدث متأخر. مثال للأجزاء المهمة من حدث إضافة طالب ثانٍ (الحقول الأخرى الحالية تبقى كما هي):

```json
{
  "schema_version": 1,
  "delivery_id": 501,
  "event": "interest.updated",
  "occurred_at": "2026-12-28T17:30:00.000000Z",
  "customer_phone": "+96890000000",
  "domain": "events",
  "actor": {"type": "assistant", "name": "UChat"},
  "data": {
    "interest": {
      "id": 41,
      "status": "interested",
      "source": "assistant",
      "student_data_revision": 2,
      "students": [
        {"id": 101, "student_name": "طالب تجريبي", "student_grade": 7, "additional_data": {}},
        {"id": 102, "student_name": "طالب آخر", "student_grade": 9, "additional_data": {}}
      ]
    },
    "event": {"id": 12, "slug": "quran-memorization-2027", "name": "كيف أحفظ القرآن؟", "requires_contract": null},
    "customer": {"id": 50, "name": "ولي أمر تجريبي", "phone": "+96890000000", "email": null}
  }
}
```

`actor` و`domain` يبقيان مرتبطين بإعداد outbound events الحالي. منذ 1.16.7، يرسل كل سحب فعلي `interest.updated` مع Snapshot كامل للأبناء النشطين فقط والمراجعة الجديدة؛ عند السحب الكامل تكون `status: "withdrawn"` و`students: []`. لا يرسل تكرار السحب نفسه حدثًا إضافيًا. هذا لا يتطلب الاشتراك في اسم Webhook جديد.


### أمثلة العقود — إصدار التوثيق 1.16.7

ملف Postman Collection المرفق في جذر المستودع `byruha_api_v1.postman_collection.json` يحتوي أمثلة Responses محفوظة لجميع المسارات أدناه. أمثلة تعليمية فقط، دون أي أسرار أو طلبات Webhook قابلة للتنفيذ.

- Public GET `/api/v1/events` و`/api/v1/events/{slug}`: تاريخ `event_date` ونص `schedule_text` ومجال الصفوف و`interest_requires_student`، و`price` عدد عشري ممثل كنص (مثل `"4.900"`). UChat GET لنفس الفعاليات تحت `/api/v1/integrations/uchat` يستخدم `price_baisa: 4900` ويضيف `interest_extra_fields`. تفاصيل الحدث فقط تشمل الوصف والعقد والخصومات وخطط الدفع؛ القوائم paginated.
- لكل PUT طالب واحد: الطلب الأول 201، والطالب التالي أو التعديل 200. إذا لم يكن مطلوبًا طالب للفعالية القديمة، يُسمح بالطلب السابق دون بيانات طالب. استخدم Student ID من الرد لتصحيح طالب، وليس ID من عائلة أخرى. GET وPUT وDELETE يعيدون الطلاب النشطين فقط؛ يدعم DELETE سحب طالب محدد بالـ`student_id` أو كامل الاهتمام.
- أخطاء 422 من FormRequest تعيد `code: "validation_failed"` و`message` و`errors`; أما أخطاء التحقق داخل العملية مثل الصف خارج 7–12 أو الطالب غير التابع أو الحقول الإضافية غير المسموحة فتعيد `message` و`errors` بصيغة Laravel دون ضمان `code`. لا تُرسل أرقام هواتف/بريد في body.
- لا يتضمن interest.created/updated حجزًا أو دفعة؛ يحتفظان بجميع الحقول القديمة ويضيفان الطلاب والمراجعة. قسم Webhook reference في Collection يضم payload كاملًا (ليس Request). التحقق من Signature على raw body، وتجاهل التكرار حسب البيئة وdelivery_id، وتخزين أعلى student_data_revision لكل interest.


## 5. Bookings وPayments

### إنشاء Booking آمن من تكرار الطلب

```http
POST /bookings
Idempotency-Key: uchat-booking-conversation-123-attempt-1
```

```json
{
  "event_id": 42,
  "family_member_ids": [201, 202],
  "coupon_code": "CAMP10"
}
```

```json
{
  "data": {
    "id": 301,
    "reference": "BRH-BKG-EXAMPLE",
    "event_id": 42,
    "state": "pending_review",
    "contract_status": "pending",
    "family_member_count": 2,
    "unit_price_baisa": 15000,
    "subtotal_baisa": 30000,
    "discount_amount_baisa": 3000,
    "total_baisa": 27000,
    "currency": "OMR",
    "cancellation": null
  }
}
```

احتفظوا بالمفتاح نفسه عند timeout أوretry لنفس العملية. تكراره مع البيانات نفسها يعيد `201` ونفس Booking بحالته الحالية؛ لا يحجز مقاعد إضافية ولا يستهلك Coupon جديدًا. اختلاف Customer أوالفعالية أوالمشاركين أوCoupon بنفس المفتاح يعيد `409 idempotency_conflict`. ترتيب `family_member_ids` لا يغيّر هوية العملية. استخدموا مفتاحًا جديدًا لعملية جديدة فقط.

قائمة `GET /bookings` تدعم `event_id` و`updated_since` و`page` و`per_page` حتى 100. استخدموا `reference` في `GET /bookings/{reference}`. يوضح `cancellation`، عند وجوده، `id` و`status` و`reason` لإلغاء الفعالية المرتبطة.

### مسار العقد حسب الحجز (1.16.7)

`contract_status` يظهر في قائمة وتفاصيل الحجوزات UChat، وكذلك قائمة الحجوزات الإدارية وفي كائن `data.booking` الخاص بالـWebhooks. القيم:

| القيمة | المعنى والإجراء |
| --- | --- |
| `not_required` | لا يلزم عقد. بعد اعتماد الحجز يمكن بدء الدفع دون إنشاء عقد أو انتظار `booking.contracts_signed`. |
| `pending` | يلزم استكمال التوقيع أو لم يحسم اشتراط العقد بعد. لا تبدأ الدفع قبل الاعتماد واستيفاء العقود المطلوبة. |
| `signed` | تم توقيع كل عقود المشاركين المطلوبة؛ يمكن بدء الدفع للحجز القابل للدفع. |

قبل الاعتماد تكون الحالة استرشادية وفق إعداد الفعالية الحالي. عند الاعتماد يُثبّت اشتراط العقد ونصه داخل الحجز؛ لا تغيّر إعدادات الفعالية اللاحقة هذا الالتزام. تتغير الحالة من `pending` إلى `signed` بعد اكتمال التوقيعات المطلوبة. العقود السابقة المحررة والموقعة تبقى محفوظة؛ لا يُعاد توليدها بسبب هذا التحديث. عند اعتماد حجز لم يُحسم شرط عقده أو يتطلب عقدًا دون نص، يعيد النظام `422`. لا تعتمدوا على `contract_status` وحده لتحديد إمكانية الدفع: يلزم أن يكون الحجز معتمدًا وغير ملغى وأن تستوفى بقية شروط الدفع والسعة.

### بدء Payment

```http
POST /bookings/BRH-BKG-EXAMPLE/payments
```

```json
{
  "payment_plan_id": 9
}
```

يختار التطبيق Full payment عند غياب Plan. بعد إنشاء Schedule يمكن تحديد `booking_installment_id` بدل اختيار Plan من جديد. يجب أن يتبع Installment الحجز نفسه، وأن يُدفع بالترتيب المعتمد، وبعد اعتماد الحجز واستيفاء شروط Booking وContracts. عندما تكون `contract_status: "not_required"` لا ينتظر العميل أي توقيع؛ عند `"pending"` لا يبدأ الدفع حتى اكتمال التوقيع المطلوب. الخطأ `422` لشروط الدفع غير المستوفاة.

```json
{
  "data": {
    "reference": "BRH-PAY-EXAMPLE",
    "amount_baisa": 13500,
    "currency": "OMR",
    "state": "pending",
    "checkout_url": "https://<payment-provider>/<checkout>"
  }
}
```

إنشاء Checkout ليس إثباتًا للدفع. انتظروا `payment.paid` أوتحققوا من `GET /payments/{reference}`. توجد `GET /payments` لقائمة Booking Payments الخاصة بالحساب. كتابة `state=paid` أوإنشاء Payment يدوي أوحذفه عبر UChat غير متاحة؛ تعيد الطرق غير المسجلة `405`.

## 6. Store وMinor Profiles وWallet

### Store order

أضيفوا أولًا عنصرًا عبر `POST /store/cart/items`:

```json
{
  "sku": "COFFEE-250",
  "quantity": 2,
  "note": "No sugar"
}
```

ثم `POST /store/orders` مع `Idempotency-Key`:

```json
{
  "customer_name": "Mona Said",
  "pickup_type": "immediate",
  "payment_method": "thawani"
}
```

يعيد Response `data.reference` و`data.status` وitem snapshots و`total_baisa` و`pricing_tier` و`payment.checkout_url` عند وجود Checkout. الأسعار والخصومات وVAT والمخزون تُحسب على الخادم. تكرار المفتاح لا ينشئ Order آخر. للطلب من Wallet أرسلوا `minor_profile_id` المملوك للحساب و`payment_method: "wallet"`، واستخدموا Cart الحساب الفرعي نفسه.

### Minor Profile

```json
{
  "family_member_id": 201,
  "consent_accepted": true,
  "notifications_consent_accepted": true
}
```

أرسلوا إلى `POST /minor-profiles` بعد عرض نصوص الموافقات التي يعيدها `GET /account`. يعيد Response بيانات الحساب و`activation_url` و`expires_at` عند إصدار رابط جديد. بيانات الموافقات الإضافية المطلوبة في الإصدار الحالي موثقة في Postman collection. يمكن إضافة مصدر صورة واحد: `avatar_url` أو`avatar_base64` أوmultipart `avatar`.

### Wallet

اقرأوا `GET /wallet?minor_profile_id=7` للحصول على الرصيد والـavailable/reserved balances. استخدموا `/wallet/movements?minor_profile_id=7&page=1&per_page=20` للسجل، و`GET /wallet/top-ups/{reference}?minor_profile_id=7` لحالة الشحن.

طلب الشحن إلى `POST /wallet/top-ups` يحتاج `Idempotency-Key` ويستقبل `amount_omr` كـdecimal string بدقة حتى 3 منازل، بين `0.100` و`100000`، و`minor_profile_id`:

```json
{
  "minor_profile_id": 7,
  "amount_omr": "5.000"
}
```

يعيد `top_up_reference` و`payment_reference` و`amount_baisa` و`status` و`checkout_url` و`expires_at`. لا يُعد الرصيد مضافًا قبل اكتمال عملية الدفع والترحيل إلى Wallet.

## 7. Webhooks الموحدة

جميع الإشعارات تذهب إلى `UCHAT_WEBHOOK_URL` باستخدام `Authorization: Bearer <UCHAT_WEBHOOK_BEARER_TOKEN>` و`Signature`، وهي مستقلة عن inbound API token. أي تهيئة جزئية تعطل الإرسال وتسجل تحذيرًا؛ staging وproduction يتطلبان HTTPS.

```json
{
  "schema_version": 1,
  "delivery_id": 123,
  "event": "booking.cancelled",
  "occurred_at": "2026-10-29T12:00:00.000000Z",
  "customer_phone": "+96891234567",
  "data": {
    "booking": {
      "id": 301,
      "reference": "BRH-BKG-EXAMPLE",
      "status": "cancelled",
      "contract_status": "signed",
      "reason": "إلغاء الفعالية",
      "cancellation_id": 17
    }
  }
}
```

من 1.16.7 يحمل `data.event.requires_contract` إعداد الفعالية الحالي و`data.booking.contract_status` حالة العقد للحجز؛ لا يُرسل `booking.contracts_signed` للحجز الذي لا يتطلب عقدًا. لا يتغير `schema_version` أو طريقة التوقيع أو رابط Webhook.

المثال مقتطف صالح من الـsnapshot؛ تحمل Webhooks أيضًا بيانات Event وCustomer وParticipants وPricing بحسب نوعها. المبالغ في `data.pricing` و`data.payment` و`data.refund` تستخدم `_baisa` كأعداد صحيحة.

| Event | بيانات `data` الأساسية |
| --- | --- |
| `customer.registered` | `customer` وبيانات Profile، دون password |
| `interest.created` / `interest.updated` | `interest` و`event` و`customer`؛ Snapshot كامل للطلاب و`student_data_revision` |
| `booking.created` / `booking.approved` | `booking` و`event` و`customer` و`participants` و`pricing` |
| `booking.cancelled` | Booking snapshot وسبب الإلغاء و`cancellation_id` عند إلغاء Event |
| `booking.contracts_signed` | Booking snapshot و`contracts` summary |
| `payment.paid` | `payment` وBooking payment status وInstallments عند الحاجة |
| `payment.refunded` | `refund` و`payment` وBooking أوWallet Top-up المرتبط |
| `event.cancelled` | `cancellation` و`event`؛ `customer_phone` يساوي `null` |
| `event.cancellation.completed` | نتيجة إكمال معالجة إلغاء Event ومجاميع Refund |
| `event.cancellation.needs_attention` | معالجة إلغاء تحتاج متابعة الإدارة |
| `store.order.{status}` | `order` وitems و`links`؛ بما فيها confirmed وaccepted وpreparing وready_for_pickup وcompleted وcancelled وexpired وrejected وrefund_pending وrefunded |
| `wallet.top_up` / `wallet.purchase` | Wallet وMovement ومراجع العملية |
| `wallet.withdrawal.{status}` | بيانات Withdrawal ومراجعها وحالتها |
| `store.refund.{status}` | بيانات طلب Refund الخاص بالـStore |
| `customer.phone.verification_code` / `minor.guardian.verification_code` | OTP و`expires_at`؛ بيانات حساسة لا تُسجل في automation logs |

إلغاء Event يبدأ بـ`event.cancelled` ثم معالجة غير متزامنة لكل Booking فعّال. يصل `booking.cancelled` لكل Booking تغيّرت حالته فعليًا، ومعه رقم العميل. لا توجد قائمة هواتف مجمعة في `event.cancelled`. قد تصل الإشعارات بترتيب مختلف؛ آخر حالة يمكن قراءتها من API.

تحققوا من `Signature` باستخدام HMAC SHA-256 للـJSON raw body والـsigning secret. خوارزمية الإرسال هي Spatie DefaultSigner؛ لا تعيدوا بناء body قبل التحقق. احتفظوا بـ`delivery_id` كمفتاح deduplication. قد تعاد الرسالة بالمفتاح نفسه عند retry؛ أعيدوا `2xx` بعد قبولها بشكل دائم، ونفذوا معالجة المساعد عبر Queue داخلي.

الإرسال `at least once`، وليس ضمانًا لوصول رسالة شبكية واحدة فقط. تُعاد المحاولة لـconnection failures و`429` و`5xx`. لا تعاد أخطاء HTTP الدائمة تلقائيًا. تتوفر أوامر الإدارة:

```bash
php artisan uchat:webhooks:dispatch-pending
php artisan uchat:webhooks:retry 123 124
```

استعادة `pending` مجدولة كل دقيقة. تبقى `delivery_id` والـsnapshot ثابتتين في retry. لا تعيد أداة الاستعادة إرسال OTP منتهية الصلاحية.

## 8. الأخطاء والانتقال

```json
{
  "code": "validation_failed",
  "message": "The request data is invalid.",
  "errors": {
    "family_member_ids": ["The selected family member is invalid."]
  }
}
```

| Status | Code / المعنى |
| --- | --- |
| 401 | `uchat_unauthorized`؛ Bearer مفقود أوغير صحيح |
| 503 | `uchat_not_configured` أو`payment_unavailable` |
| 422 | `validation_failed`؛ افحصوا `errors` و`reasons` عند وجودها |
| 409 | `idempotency_conflict` أو`customer_account_required` أو`customer_already_exists` أو`minor_account_lifecycle_required` |
| 404 | السجل غير موجود أوغير مملوك لصاحب الهاتف |
| 429 | تجاوز Rate limit؛ افحصوا `Retry-After` |

تم إلغاء مسارات `/api/v1/customers/**` و`/api/v1/integrations/assistant/**`. عمليات Account وMinor Profiles وWallet لم تعد تحت `/uchat/store`. لا توجد aliases أوredirects للمسارات القديمة. تبقى `/api/v1/events` العامة و`/api/webhooks/thawani` مستقلة؛ يستخدم UChat مسارات Events الموجودة داخل المدخل الموحد.

عند النشر يجب تحديث workflow URLs وHeaders وMoney parsers وWebhook receiver معًا. يحتفظ مسؤول التطبيق بقيمة API token وStore owner secret الحالية عند نقل أسماء الإعدادات. لا تتعاملوا مع هذا المستند كإثبات أن staging نُشر أوأن credentials فُحصت عليه.

## Private administrative WhatsApp adapter

n8n calls the following endpoints over HTTPS using a **separate** administrative Bearer token stored in n8n Credentials. Never place it in a WhatsApp message, customer workflow, model prompt or export. The API does not authenticate the WhatsApp sender: the administrative workflow must verify the owner against a trusted server-side identity/allowlist before any request and require an explicit owner confirmation for the exact reference and approve/reject/cancel operation. Do not let a text prompt or customer workflow reach these endpoints. Leave reviews disabled until those controls are tested.

All paths below start with /api/v1/integrations/admin. Grants are evaluated against the current permissions of the dedicated staff account configured on the server. No Super Admin is needed. Responses contain no contracts, phone numbers, emails, civil IDs, provider payloads or payment credentials.

| Request | Staff permission | Filters / body |
| --- | --- | --- |
| GET /bookings | ViewAny:Booking | reference (exact), event_id, state, optional from/to on booking creation |
| POST /bookings/{reference}/approve | Approve:Booking | Empty body; only a pending booking can be approved |
| POST /bookings/{reference}/reject | Update:Booking | Required reason string, up to 1000 characters; payments in progress or recorded require staff review |
| POST /bookings/{reference}/cancel | Cancel:Booking | Required nonblank reason, up to 1000 characters; approved bookings only, paid or unpaid; pending payment attempts require staff reconciliation |
| GET /payments | ViewAny:Payment | Required from/to on paid_at; recorded payments, not a net-sales report. For booking payments, `subject_type=booking` and `subject_reference` is the booking reference (including historical payments); `reference` remains the payment reference. Other subjects retain their stored values. |
| GET /refunds | ViewAny:PaymentRefund | Required from/to on processed_at; completed Finance refunds |
| GET /store/orders | ViewAny:Order | Optional from/to on order creation; current status and paid_at are returned |
| GET /store/refunds | ViewAny:OrderRefundRequest | Required from/to on paid_at; completed store payouts including cash |
| GET /customers | ViewAny:Customer | Optional literal name substring (`search`, 2–100 characters) and from/to on registration; only id, name and creation time |
| GET /customers/{id} | View:Customer | Customer and linked family members; bookings/orders also require their respective ViewAny permissions |

Lists return data, total, current_page and per_page (default 20, max 50, pages 1–1000). Date filters use inclusive Muscat calendar dates in YYYY-MM-DD, maximum 93 days. Amounts are integer baisa plus currency. Store refunds may link to the same Finance refund via payment_refund_id; do not sum both feeds as if disjoint. Store paid orders and payment records are also distinct views. Do not infer net collections without considering refunds and source.

The private booking list keeps its existing pagination and fields. Each row also includes:

- `event_title`, `customer_id`, and `customer_name` (parent/guardian; not the phone number).
- `participants`: array of `{name, age, grade}`. The booking links to the registered participant profile, not a historical snapshot of name or grade. Age is in whole years on the booking creation date in Muscat. Missing values are null. No birth dates, schools, health notes, or contact details are returned.
- `amount_baisa` (booking total), `paid_baisa` (verified collections less completed refunds, excluding pending payments and refunds), `currency`, and `payment_status`. Status is `not_required` for a zero total, otherwise `unpaid`, `partially_paid`, `paid`, or `refunded` if a previously collected payment was fully refunded and nothing remains collected. This is separate from the booking review `state`.
- `updated_at`, `reviewed_at`, and `reviewer_name`. Review fields may be null; when reviewed via integration the reviewer is the configured staff account, not a verified WhatsApp user name.

With administrative outbound events enabled, `booking.created`, `booking.approved`, `booking.cancelled`, and `booking.contracts_signed` add only `participant_count`, `amount_baisa`, `paid_baisa`, `currency`, `payment_status`, `updated_at`, and `reviewed_at` to `data.booking`. This is a snapshot at event generation. No new participant personal fields or reviewer names are sent to the shared webhook; existing fields are unchanged. To fetch current authorized details, query `GET /bookings?reference={{booking_reference}}&per_page=1` from the private workflow.

Use `GET /customers?search=...` to find matching customer names, then select the correct numerical ID rather than assuming a name is unique. The detail response contains `data.id`, `data.name`, `data.created_at`, and `data.family_members` (ID, name, grade). It adds `data.bookings` only with `ViewAny:Booking` (booking reference, event ID/title, state, creation date), and `data.orders` only with `ViewAny:Order` (order reference, status, creation date, total and currency). An authorized section without records returns an empty page; an unauthorized section is omitted. Each included section has `data`, `current_page`, `last_page`, `per_page`, and `total`; use `family_members_page`, `bookings_page`, and `orders_page` independently with the shared `per_page` (default 20, max 50). No phone, email, birth date, school, address, health note or payment credential is returned.

Approval/rejection actions return data.reference and data.status (approved or rejected). Repeating the same decision by the same configured actor without changing a rejection reason is safe; opposing/stale decisions return 409. Invalid credentials return 401, missing permission or disabled reviews 403, unknown booking 404, invalid inputs 422, disabled/unconfigured integration 503. Approval creates contracts using the existing approval service and records booking.approved. Rejection retains rejected as the booking status and produces the existing booking.cancelled event with that status. An internal review reason is not included in the webhook. With booking review or administrative outbound events enabled, website/staff transitions to Rejected also emit this event; consumers must distinguish Rejected from Cancelled using data.booking.status. With both flags off, existing website rejection webhook behavior is unchanged.

### Cancel an approved booking (individual withdrawal)

Enable `BYRUHAA_ADMIN_BOOKING_CANCEL_ENABLED=true` only after deploying the migration, granting `Cancel:Booking` to the dedicated integration staff identity, and testing the owner-only confirmation path in n8n. The flag defaults to false and is independent of approve/reject. Use an exact booking reference, not a customer's name. Example request: `{"reason":"Guardian requested withdrawal; owner approved"}`.

A successful `200` response, e.g. for a paid booking, is `{"data":{"reference":"10000123","status":"cancelled","refund_review_required":true,"paid_baisa":249000,"currency":"OMR"}}`. `paid_baisa` is net confirmed collection, not an approved refund amount. Cancellation voids active contracts (retaining signed content and evidence), voids unpaid installments, releases allocated seats even if paid, and blocks further payment/signing. No payment or refund is initiated by the cancellation. A positive remaining collection sets `refund_review_required=true`; Finance uses the bookings filter **Finance refund review required**, reviews the agreement/receipts, performs any appropriate payout through the existing Finance refund action, then completes the review (requires `Update:PaymentRefund` and booking view access). The private booking list also returns `refund_review_required`. A late verified payment on an individually cancelled booking is referred to Finance, not automatically refunded by reconciliation.

An unresolved pending payment attempt (including in-flight session creation), a booking not approved, a cancelled event, or a conflicting repeat returns `409` without cancelling. Reconcile/close pending payment attempts using the staff panel first; never confirm cancellation to the customer on a non-2xx response. Repeating the same cancellation reason by the same integration staff account returns the current cancelled status without another webhook; a different reason or actor returns `409`. Use normal `401`, `403`, `404`, `422`, `503` semantics as above. The existing `booking.cancelled` webhook has `data.booking.status="cancelled"` (rejected remains `"rejected"`), reason and `refund_review_required` for these administrative cancellations, plus the usual actor/domain when the outbound metadata flag is enabled. Deduplicate deliveries by delivery_id and do not claim funds were refunded until `payment.refunded` confirms completion.

### Rollout checklist

1. Deploy the reviewed release to staging, then use an approved dedicated Filament staff identity. Grant only the permissions needed. Set BYRUHAA_ADMIN_INTEGRATION_STAFF_USER_ID and a newly generated BYRUHAA_ADMIN_INTEGRATION_TOKEN (32+ random characters) in secret storage. It must differ from UCHAT_API_TOKEN. Keep administrative integration flags false for a new environment until staging is verified. For the read pilot enable only BYRUHAA_ADMIN_INTEGRATION_ENABLED. Enable BYRUHAA_ADMIN_BOOKING_REVIEW_ENABLED only after the owner-only confirmation path is verified. Refresh config/route caches and restart long-running workers using the normal release procedure.
2. Check the existing UCHAT_WEBHOOK_URL, UCHAT_WEBHOOK_BEARER_TOKEN and UCHAT_WEBHOOK_SIGNING_SECRET against the approved n8n production workflow. This is a shared outbound stream that includes verification events and customer/participant data. Do not repoint it wholesale to an unreviewed workflow. Verify raw-body signature, Bearer authentication, restricted workflow access/retention, and deduplication by environment plus delivery_id.
3. Confirm the worker listens to BYRUHAA_WEBHOOK_QUEUE (default default) and the existing scheduler runs uchat:webhooks:dispatch-pending every minute. Match real, authorized event samples from both supported channels to delivered_at and the same delivery_id in n8n. Queueing alone does not establish receipt. Do not bulk replay old deliveries.
4. Verify the nine requested event types from the existing event list. payment.paid represents verified booking payments, not all store/wallet collections; payment.refunded is emitted after completion. For store orders/refunds also consume store.order.{status} and store.refund.{status}. For minor-wallet movements use wallet.top_up, wallet.top_up_refund, wallet.purchase, wallet.purchase_reversal, wallet.purchase_refund and wallet.withdrawal when emitted; withdrawal workflow status is a separate wallet.withdrawal.{status} stream.


### Administrative outbound events, first cut

Enable BYRUHAA_ADMIN_OUTBOUND_EVENTS_ENABLED independently of access to the administrative API. It defaults to false. It does not change the existing production URL, signing secret, Bearer, queue or retry configuration. Existing snapshots are not rewritten. New snapshots retain schema_version, delivery_id, event, occurred_at and customer_phone, adding domain and actor. The name is a server-derived display name or null when no reliable name is known; never use message text or passed actor headers as the actor. System and unidentified actions report a null name. n8n must tolerate additional fields and distinguish a service-account name from evidence of who confirmed a WhatsApp action.

| Event | Domain and behavior |
| --- | --- |
| booking.approved / booking.cancelled | events; shared approval or cancellation path, including admin/API. A rejected booking is booking.cancelled with data.booking.status = rejected; it is not a cancellation of an approved booking. Internal review notes are not copied. |
| event.updated | events; operational changed_fields under data plus a post-change event snapshot, including state, enrollment, dates, capacity, prices, discounts and priority; no participant fields or contract HTML. Covers the Filament event editor (including price tiers) and event-specific discount changes. A priority-only edit adds `priority` to `data.changed_fields` and returns the new integer under `data.event.priority`; no-op edits do not create a delivery. |
| refund.created | events for the supported staff booking-payment action; includes the pending or manual_required state, amount in baisa, currency and references. When the same refund progresses from pending to manual_required, a new delivery is sent for that state. Correlate by refund reference and apply updates idempotently; transport arrival can be out of order. Completion remains payment.refunded. |
| store.order.{status} / store.refund.{status} | coffee; use the existing events. No duplicate order.status_changed alias. |

n8n: separate the existing verification/OTP paths from the reporting intake. Preserve the exact raw-body signature verification, reject unexpected delivery sources, and deduplicate using environment and delivery_id. Do not have a cancellation automation run on a rejected booking unless that is explicitly intended. Enable the outbound-events flag only after testing the destination with a staging replay/sample of each priority event. Keep the WhatsApp approval endpoint disabled until the separate authenticated owner confirmation flow has passed staging.

Installment reminders, administrative customer-change/deletion events, and optional wallet adjustments are subsequent work. An accepted account-delete request is not proof that customer data was deleted. Store refunds continue to use their existing dedicated event family.

## Event Add-ons (new feature, separate from coffee catalog)

Status: implementation on feature/event-addons, sales disabled by default. Enable the global setting and the event-specific policy only after deployment, review and successful end-to-end tests. The Quran event's sale closes at `2027-01-04T09:00:00+04:00` (Muscat); a checkout created before closing receives the configured grace period, default 45 minutes. All purchase and refund amounts use integer OMR baisa.

Use the established UChat Bearer authentication, `X-WhatsApp-Phone` and `Accept-Language`; the customer ID is derived from the authenticated integration and never supplied by the caller. No minor can purchase for another booking. All references refer to paid, confirmed bookings and participant IDs are `booking_family_member_id`, not the family member master ID. Event amounts and original booking/contract/installments are unchanged.

| Method | Path (relative to /api/v1/integrations/uchat) | Request |
|---|---|---|
| GET | /bookings/{reference}/addons | none; eligibility, close time, participant catalog and existing choices |
| GET | /bookings/{reference}/addon-cart | none; cart revision, quote_hash, totals, validation |
| PUT | /bookings/{reference}/addon-cart/items | booking_family_member_id, addon_id; one line per pair |
| DELETE | /bookings/{reference}/addon-cart/items/{line_id} | none |
| POST | /bookings/{reference}/addon-orders | Idempotency-Key header; cart_revision and quote_hash from fresh cart |
| POST | /addon-orders/{reference}/payment | none; payment reference and checkout_url |
| GET | /addon-orders/{reference} | none; payment and line status |
| POST | /addon-orders/{reference}/refund-requests | Idempotency-Key header; line_ids array and reason; only requests Finance review |

Cart selection body (synthetic):
```json
{"booking_family_member_id":41,"addon_id":12}
```
The cart returns `data.revision`, `data.quote_hash`, `data.valid`, `data.errors`, `data.lines`, `data.total_baisa` and `data.currency`. A line ID is stable for this cart. Read a fresh quote before checkout. The server recomputes prices, capacity and prerequisites and refuses stale quotes. The order response is 201 on creation and 200 on same-key replay. A changed input with reused key or stale quote returns HTTP 409 (`idempotency_conflict`). Use 422 validation errors for closed sales, missing prerequisites, ineligible booking or unavailable capacity. A different guardian's booking/order is 404. Do not blindly retry a payment marked `payment_review_required`; ask Finance to reconcile.

Payment body is empty. Example confirmed order status:
```json
{"data":{"reference":"10000099","booking_reference":"10000042","status":"paid","total_baisa":4900,"currency":"OMR","payment_reference":"10000100","expires_at":"2027-01-04T05:40:00+00:00","paid_at":"2027-01-04T05:05:00+00:00","paid_baisa":4900,"refunded_baisa":0,"refund_requests":[],"lines":[{"id":91,"booking_family_member_id":41,"participant_name":"Synthetic student","addon_id":12,"code":"overnight","name":"Overnight","amount_baisa":4900,"status":"paid"}]}}
```
Example refund request to Finance: `{"line_ids":[91],"reason":"Guardian requests cancellation"}`. No direct gateway refund by Salma. Status `pending_review`, `processing`, `manual_required`, `refunded`, `rejected`; never claim money returned merely because an order was cancelled.

A fully paid eligible booking exposes can_purchase_addons: true and addons_url in the booking response and in the final booking payment.paid webhook. The add-on catalog also returns addons_url; the URL stays authenticated and does not grant access by itself. When disabled or ineligible the booking response sets can_purchase_addons: false, addons_url: null. Order responses additionally expose paid_baisa, refunded_baisa (for the original capture), and refund_requests with reference, status, requested_baisa, and line_ids. Late or duplicate captured payments create a Finance review automatically; an extra-capture refund has no service lines and does not cancel the original confirmed services.

The web page for an owned booking is `/customer/bookings/{reference}/addons` (customer session or login with existing Magic Link). API does not depend on this browser path. Both use the same service and actual booking participant records.

### Webhooks (signed, same outbound endpoint)

`event_addon_order.created`, `event_addon_order.paid`, `event_addon_order.cancelled`, `event_addon_order.payment_review_required`, `event_addon_refund.requested`, `event_addon_refund.updated`. Generic `payment.paid` and `payment.refunded` are also emitted for recorded add-on payments; use the subject_type `event_addon_order` and `subject_reference` (separate order reference) to distinguish these from course fees. Deduplicate using delivery_id. For the new events domain is `events`, with existing actor metadata when enabled. No checkout link in webhook payload.

Synthetic paid event:
```json
{"schema_version":1,"delivery_id":123,"event":"event_addon_order.paid","domain":"events","actor":{"type":"system","name":null},"occurred_at":"2027-01-04T05:05:00.000000Z","customer_phone":"+96890000000","data":{"booking":{"reference":"10000042"},"order":{"reference":"10000099","booking_reference":"10000042","status":"paid","total_baisa":4900,"currency":"OMR","payment_reference":"10000100","expires_at":"2027-01-04T05:40:00+00:00","paid_at":"2027-01-04T05:05:00+00:00","paid_baisa":4900,"refunded_baisa":0,"refund_requests":[],"lines":[{"id":91,"booking_family_member_id":41,"participant_name":"Synthetic student","addon_id":12,"code":"overnight","name":"Overnight","amount_baisa":4900,"status":"paid"}]}}}
```

Event cancellation includes paid add-on refunds and unresolved payments in its existing cancellation outcome. Refunding specific add-on lines does not refund the original booking or release its main seat. Full event cancellation follows its existing approval/workflow, separately settling all captured booking and add-on payments. Refund ledger records clear customer deposits rather than store revenue.
