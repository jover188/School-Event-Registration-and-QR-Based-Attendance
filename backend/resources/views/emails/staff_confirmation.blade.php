<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm Your Attendify Account</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f6fb;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111827;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f4f6fb;padding:32px 16px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #e5e7eb;">
                    <tr>
                        <td style="background-color:#1e3a8a;padding:24px 28px;color:#ffffff;">
                            <div style="font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#bfdbfe;">Attendify Staff Portal</div>
                            <h1 style="margin:6px 0 0;font-size:22px;line-height:1.3;font-weight:700;color:#ffffff;">Confirm your {{ $roleLabel }} account</h1>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:28px;">
                            <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#374151;">
                                Hello,
                            </p>
                            <p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#374151;">
                                An administrator created {{ $roleArticle ?? 'a' }} <strong>{{ $roleLabel }}</strong> account for <strong>{{ $recipientEmail }}</strong> in the School Event Registration &amp; QR-Based Attendance System.
                            </p>

                            <div style="margin:0 0 20px;padding:16px;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">
                                <div style="font-size:12px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:8px;">Sign-In Details</div>
                                <div style="font-size:14px;line-height:1.7;color:#0f172a;">
                                    <strong>Role:</strong> {{ $roleLabel }}<br>
                                    <strong>Email:</strong> {{ $recipientEmail }}<br>
                                    @if (!empty($initialPassword))
                                        <strong>Temporary Password:</strong> <code style="background:#e2e8f0;padding:2px 6px;border-radius:4px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;">{{ $initialPassword }}</code>
                                    @else
                                        <strong>Password:</strong> Use the password provided by your administrator
                                    @endif
                                </div>
                            </div>

                            <p style="margin:0 0 24px;font-size:15px;line-height:1.6;color:#374151;">
                                Click the button below to confirm your email address and activate your account in one click before signing in:
                            </p>

                            <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 0 24px;">
                                <tr>
                                    <td style="border-radius:10px;background-color:#2563eb;">
                                        <a href="{{ $confirmationUrl }}" target="_blank" rel="noopener"
                                           style="display:inline-block;padding:14px 26px;font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:10px;">
                                            Confirm Account
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            @if (!empty($otpCode))
                                <div style="margin:0 0 20px;padding:14px 16px;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;">
                                    <div style="font-size:12px;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:0.05em;">Verification Code (Optional)</div>
                                    <div style="margin-top:4px;font-size:20px;font-weight:700;letter-spacing:0.18em;color:#0f172a;">{{ $otpCode }}</div>
                                </div>
                            @endif

                            <p style="margin:0 0 10px;font-size:13px;line-height:1.5;color:#6b7280;">
                                This 1-click confirmation link expires in 24 hours. Please change your password after signing in. If the button does not open, copy and paste this URL into your browser:
                            </p>
                            <p style="margin:0 0 20px;font-size:12px;line-height:1.5;word-break:break-all;color:#2563eb;">
                                {{ $confirmationUrl }}
                            </p>
                            <p style="margin:0;font-size:12px;line-height:1.5;color:#9ca3af;">
                                If you were not expecting this account, you can safely ignore this email — your account will remain inactive until confirmed.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
