<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>You're invited to Aayojan AI Ping</title>
</head>
<body style="margin:0;background:#f3f6f5;color:#18212b;font-family:Arial,Helvetica,sans-serif;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f6f5;padding:32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e4e9e7;border-radius:16px;overflow:hidden;">
                    <tr>
                        <td align="center" style="background:#111b18;padding:22px 28px;">
                            <img src="{{ $message->embed(public_path('img/logo.png')) }}" alt="Aayojan AI Ping" width="300" style="display:block;width:100%;max-width:300px;height:auto;border:0;">
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:34px 34px 24px;">
                            <p style="margin:0 0 10px;color:#11824c;font-size:12px;font-weight:700;letter-spacing:1px;text-transform:uppercase;">Workspace invitation</p>
                            <h1 style="margin:0 0 18px;color:#18212b;font-size:25px;line-height:1.3;">You're invited, {{ $inviteeName }}</h1>
                            <p style="margin:0 0 16px;color:#45524d;font-size:15px;line-height:1.7;">
                                <strong>{{ $inviterName }}</strong> invited you to join their Aayojan AI Ping workspace as a <strong>{{ $role }}</strong>.
                            </p>
                            <p style="margin:0 0 24px;color:#66736e;font-size:14px;line-height:1.6;">
                                This invitation is for {{ $inviteeEmail }} and expires on {{ $expiresAt }}.
                            </p>
                            <table role="presentation" cellspacing="0" cellpadding="0">
                                <tr>
                                    <td style="border-radius:8px;background:#11824c;">
                                        <a href="{{ $invitationUrl }}" style="display:inline-block;padding:13px 22px;color:#ffffff;font-size:15px;font-weight:700;text-decoration:none;">Accept invitation</a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:26px 0 8px;color:#66736e;font-size:12px;line-height:1.6;">If the button doesn't work, copy and paste this link into your browser:</p>
                            <p style="margin:0;word-break:break-all;font-size:12px;line-height:1.6;">
                                <a href="{{ $invitationUrl }}" style="color:#11824c;">{{ $invitationUrl }}</a>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="border-top:1px solid #e8edeb;padding:18px 34px 22px;color:#7a8580;font-size:12px;line-height:1.6;">
                            This email was sent by {{ $inviterName }}. If you weren't expecting this invitation, you can ignore this email.
                            <br><strong style="color:#47534e;">Aayojan AI Ping</strong> · WhatsApp Messenger for Business
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
