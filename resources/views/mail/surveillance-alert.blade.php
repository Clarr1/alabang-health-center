<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>SEW alert notification</title>
    <style>
        @media only screen and (max-width: 600px) {
            .email-shell { width: 100% !important; }
            .email-padding { padding: 24px 20px !important; }
            .email-title { font-size: 26px !important; line-height: 34px !important; }
            .metric { display: block !important; width: auto !important; padding: 12px 16px !important; }
            .detail-label, .detail-value { display: block !important; width: auto !important; }
            .detail-label { padding: 14px 16px 4px !important; border-bottom: 0 !important; }
            .detail-value { padding: 0 16px 14px !important; border-top: 0 !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background-color:#f6f7fb;font-family:Arial,Helvetica,sans-serif;color:#26344b;-webkit-text-size-adjust:100%;">
    @if ($alert['is_demo'] ?? false)
        <p style="padding:16px;font-weight:bold;color:#9c1830;">DEMO ONLY: fictional patients. Software exercise only; this message does not report a real public health event.</p>
    @endif
    <div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;mso-hide:all;">{{ $alert['classification'] }}: {{ $alert['syndrome'] }}. Aggregate surveillance information for investigation.</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f6f7fb;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" class="email-shell" width="640" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:640px;background-color:#ffffff;border:1px solid #e2e6ef;border-radius:16px;border-spacing:0;overflow:hidden;">
                    <tr>
                        <td class="email-padding" style="padding:26px 28px;background-color:#ffffff;border-radius:16px 16px 0 0;">
                            <p style="margin:0 0 8px;color:#ac3d6b;font-size:11px;line-height:18px;font-weight:700;letter-spacing:1px;text-transform:uppercase;">Syndromic Early Warning Notification</p>
                            <h1 style="margin:0;color:#26344b;font-size:23px;line-height:31px;font-weight:700;">Alabang Health Center</h1>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-padding" style="padding:26px 28px;background-color:#fff0f2;">
                            <h2 class="email-title" style="margin:0 0 14px;color:#26344b;font-size:30px;line-height:38px;font-weight:700;overflow-wrap:anywhere;">Possible unusual increase in {{ $alert['syndrome'] }}</h2>
                            <p style="margin:0;color:#3e4b60;font-size:15px;line-height:23px;">Please review this statistical signal and coordinate investigation with Alabang Health Center.</p>
                        </td>
                    </tr>
                    <tr>
                        <td class="email-padding" style="padding:24px 28px;background-color:#ffffff;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;background-color:#f6f7fb;border:1px solid #e2e6ef;border-radius:12px;">
                                <tr>
                                    <td class="metric" width="32%" valign="top" style="padding:18px 16px;">
                                        <p style="margin:0 0 6px;color:#627089;font-size:12px;line-height:18px;">Observed cases</p>
                                        <p style="margin:0;color:#b0132c;font-size:23px;line-height:30px;font-weight:700;">{{ $alert['observed'] }}</p>
                                    </td>
                                    <td class="metric" width="33%" valign="top" style="padding:18px 12px;">
                                        <p style="margin:0 0 6px;color:#627089;font-size:12px;line-height:18px;">Expected baseline</p>
                                        <p style="margin:0;color:#26344b;font-size:21px;line-height:30px;font-weight:700;">{{ $alert['expected'] ?? 'Not available' }}</p>
                                    </td>
                                    <td class="metric" width="35%" valign="top" style="padding:18px 16px;">
                                        <p style="margin:0 0 6px;color:#627089;font-size:12px;line-height:18px;">Minimum case threshold</p>
                                        <p style="margin:0;color:#26344b;font-size:23px;line-height:30px;font-weight:700;">{{ $alert['minimum'] ?? 'Not available' }}</p>
                                    </td>
                                </tr>
                            </table>
                            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;margin-top:20px;border:1px solid #e2e6ef;border-radius:12px;border-spacing:0;table-layout:fixed;">
                                <thead>
                                    <tr><th colspan="2" align="left" style="padding:16px;color:#26344b;font-size:16px;line-height:23px;font-weight:700;">Alert details</th></tr>
                                </thead>
                                <tbody>
                                    @foreach (['reference' => 'Alert reference', 'syndrome' => 'Syndrome category', 'period' => 'Detection period (rolling 48 hours)', 'detected' => 'Detection date and time'] as $key => $label)
                                    <tr>
                                        <th class="detail-label" scope="row" width="36%" align="left" valign="top" style="width:36%;padding:13px 16px;border-top:1px solid #e2e6ef;color:#627089;font-size:13px;line-height:20px;font-weight:400;">{{ $label }}</th>
                                        <td class="detail-value" valign="top" style="padding:13px 16px;border-top:1px solid #e2e6ef;color:#26344b;font-size:13px;line-height:20px;overflow-wrap:anywhere;word-break:break-word;">{{ $alert[$key] ?? 'Not available' }}</td>
                                    </tr>
                                    @endforeach
                                    <tr>
                                        <th class="detail-label" scope="row" width="36%" align="left" valign="top" style="width:36%;padding:13px 16px;border-top:1px solid #e2e6ef;color:#627089;font-size:13px;line-height:20px;font-weight:400;">Location</th>
                                        <td class="detail-value" valign="top" style="padding:13px 16px;border-top:1px solid #e2e6ef;color:#26344b;font-size:13px;line-height:20px;">Barangay Alabang, Muntinlupa City</td>
                                    </tr>
                                </tbody>
                            </table>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%;margin-top:20px;background-color:#fff0f2;border:1px solid #f2b6c1;border-radius:12px;">
                                <tr><td style="padding:16px;">
                                    <p style="margin:0 0 10px;color:#9c1830;font-size:14px;line-height:21px;font-weight:700;">This statistical alert is a signal for investigation and does not independently confirm an outbreak.</p>
                                    <p style="margin:0;color:#9c1830;font-size:13px;line-height:21px;">Coordinate with Alabang Health Center through approved public health communication channels. Share any necessary patient information only through approved secure procedures.</p>
                                </td></tr>
                            </table>
                            @if ($alert['contact'])
                            <p style="margin:18px 0 0;color:#627089;font-size:13px;line-height:21px;">Official contact: {{ $alert['contact'] }}</p>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td class="email-padding" style="padding:18px 28px;background-color:#f6f7fb;border-radius:0 0 16px 16px;">
                            <p style="margin:0;color:#627089;font-size:12px;line-height:19px;">Generated by the Alabang Health Center System. This notification contains aggregate surveillance information.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
