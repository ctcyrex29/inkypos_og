<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $heading }}</title></head>
<body style="margin:0;padding:0;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;padding:24px 0;">
    <tr><td align="center">
      <table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;">
        <tr><td style="background:#1e1b4b;padding:20px 28px;color:#ffffff;font-size:20px;font-weight:bold;">InkyPOS</td></tr>
        <tr><td style="padding:28px;">
          <h1 style="margin:0 0 16px;font-size:20px;">{{ $heading }}</h1>
          @foreach ($lines as $line)
            <p style="margin:0 0 12px;font-size:15px;line-height:1.5;">{{ $line }}</p>
          @endforeach
          @if ($action)
            <p style="margin:24px 0 8px;"><a href="{{ $action['url'] }}" style="background:#4f46e5;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:bold;display:inline-block;">{{ $action['label'] }}</a></p>
          @endif
        </td></tr>
        <tr><td style="padding:16px 28px;background:#f8fafc;color:#64748b;font-size:12px;">{{ $footer }}</td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
