<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Welcome to Aayojan AI Ping!</title>
</head>
<body style="margin:0;padding:0;background:#eef5f1;color:#18332b;font-family:Arial,sans-serif;">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#eef5f1;">
    <tr>
        <td align="center" style="padding:24px 12px;">
            <!--[if mso]><table role="presentation" width="560" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #d7e6de;border-radius:14px;">
                <tr>
                    <td style="padding:24px 24px 16px;">
                        <img src="{{ $logoUrl }}" alt="Aayojan AI Ping" width="160" style="display:block;width:160px;max-width:100%;height:auto;border:0;color:#18332b;">
                    </td>
                </tr>
                <tr>
                    <td style="padding:8px 24px 28px;font-size:16px;line-height:1.55;">
                        <h1 style="margin:0 0 16px;font-size:26px;line-height:1.2;color:#16382d;">Welcome, {{ $recipientName }}!</h1>
                        <p style="margin:0 0 14px;">Your Aayojan AI Ping workspace is ready. Bring your WhatsApp conversations, contacts, broadcasts, and team collaboration together in one place.</p>
                        <p style="margin:0 0 22px;">Verify your address using the separate verification email. Then open your workspace to connect WhatsApp and get started.</p>
                        <table role="presentation" cellspacing="0" cellpadding="0"><tr>
                            <td bgcolor="#076b51" style="border-radius:8px;mso-padding-alt:12px 22px;">
                                <a href="{{ $appUrl }}" style="display:inline-block;padding:12px 22px;color:#ffffff;font-weight:bold;text-decoration:none;mso-padding-alt:0;">Get Started</a>
                            </td>
                        </tr></table>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 24px;border-top:1px solid #d7e6de;font-size:14px;line-height:1.5;color:#35594c;">
                        Need help? Email <a href="mailto:{{ $supportEmail }}" style="color:#076b51;">{{ $supportEmail }}</a>.
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
