<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>تأكيد الدخول الآمن | بيرحاء</title>
    <style>
        * { box-sizing: border-box }
        body { margin: 0; min-height: 100svh; padding: 1.25rem; display: grid; place-items: center; background: #f5faf7; color: #123329; font: 16px/1.65 system-ui, sans-serif }
        main { width: min(100%, 28rem); padding: 2rem; background: #fff; border: 1px solid #d5e6db; border-radius: 1rem; box-shadow: 0 16px 48px #12332912 }
        h1 { margin: 0 0 .75rem; font-size: 1.5rem } p { margin: .5rem 0 1.25rem; color: #385649 }
        form { display: grid; gap: 1rem } label { display: block; font-weight: 600 }
        input[type=text] { width: 100%; padding: .8rem; border: 1px solid #afc8b7; border-radius: .5rem; font: inherit }
        button { border: 0; border-radius: .65rem; padding: .85rem 1rem; background: #067a4e; color: #fff; font: inherit; font-weight: 700; cursor: pointer }
        button:disabled { background: #c2cec6; color: #405649; cursor: not-allowed }
        a { color: #067a4e } .error { color: #982c2c } .note { font-size: .88rem; color: #385649 }
        :focus-visible { outline: 3px solid #2a8069; outline-offset: 3px }
    </style>
</head>
<body>
<main>
    <h1>تأكيد الدخول إلى بيرحاء</h1>
    @if ($state === 'confirm')
        <p>إذا طلبت رابط الدخول بنفسك، اضغط على متابعة. لن يُستخدم رابطك بمجرد فتح هذه الصفحة.</p>
        <form method="POST" action="{{ route('customer.magic-link.redeem', absolute: false) }}">
            @csrf
            <input id="credential" name="credential" type="hidden" value="">
            <button type="submit" id="confirm" disabled>تأكيد المتابعة</button>
        </form>
        <p id="missing" role="status" hidden class="error">الرابط غير مكتمل. اطلب رابطًا جديدًا.</p>
        <noscript><p class="error">يرجى فتح الرابط في متصفح يدعم JavaScript.</p></noscript>
        <script nonce="{{ $nonce }}">
            (() => {
                const value = location.hash.slice(1);
                history.replaceState(null, '', location.pathname);
                if (/^[a-f0-9]{64}$/.test(value)) {
                    document.getElementById('credential').value = value;
                    document.getElementById('confirm').disabled = false;
                } else {
                    document.getElementById('missing').hidden = false;
                }
            })();
        </script>
    @elseif ($state === 'registration_required')
        <p>تم التحقق من امتلاكك لرقم واتساب. أكمل إنشاء حسابك باسم ولي الأمر فقط، دون كلمة مرور.</p>
        @if ($registrationErrors !== [])
            <ul class="error" role="alert">
                @foreach ($registrationErrors as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif
        <form method="POST" action="{{ route('customer.magic-link.redeem', absolute: false) }}">
            @csrf
            <input type="hidden" name="credential" value="{{ $credential }}">
            <input type="hidden" name="register" value="1">
            <label for="name">اسم ولي الأمر</label>
            <input type="text" name="name" id="name" value="{{ $name }}" autocomplete="name" maxlength="255" required>
            <label><input type="checkbox" name="consent_accepted" value="1" required> أوافق على شروط الاستخدام وسياسة الخصوصية.</label>
            <x-policy-links :pages="['terms', 'privacy']" label="راجع قبل إنشاء الحساب" />
            <button type="submit">إنشاء الحساب والمتابعة</button>
        </form>
    @elseif ($state === 'legacy_login_required')
        <p class="error">رقم الهاتف لهذا الحساب القديم لم يُوثَّق سابقًا. حفاظًا على بياناتك، سجّل الدخول بكلمة المرور الحالية مرة واحدة، ثم اطلب رابط تحقق من داخل الحساب.</p>
        <p><a href="{{ route('login', absolute: false) }}">الدخول بكلمة المرور</a></p>
    @elseif ($state === 'different_session')
        <p class="error">لديك حساب آخر مفتوح في هذا المتصفح. سجّل خروجك منه ثم افتح رابطك مرة أخرى.</p>
    @else
        <p class="error">الرابط غير صالح أو انتهت صلاحيته أو سبق استخدامه. اطلب رابطًا جديدًا.</p>
    @endif
    <p class="note"><a href="{{ route('customer.magic-link.request', absolute: false) }}">طلب رابط دخول جديد</a> · لا تشارك رابط الدخول مع أحد.</p>
</main>
</body>
</html>
