<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f5efe6;font-family:Arial,sans-serif;color:#1c1a17;">
    <div style="max-width:520px;margin:0 auto;background:#ffffff;padding:24px;border-radius:6px;">
        <p style="margin:0 0 4px;font-size:13px;color:#8a7a5c;">Martisana</p>
        <h1 style="margin:0 0 16px;font-size:20px;">{{ $title }}</h1>
        @foreach ($details as $detail)
            <p style="margin:0 0 8px;font-size:15px;">{{ $detail }}</p>
        @endforeach
        <p style="margin:24px 0 0;">
            <a href="{{ $url }}" style="display:inline-block;padding:10px 20px;background:#1c1a17;color:#ffffff;text-decoration:none;border-radius:4px;">{{ $button }}</a>
        </p>
    </div>
</body>
</html>
