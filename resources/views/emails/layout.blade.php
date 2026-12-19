{{-- Kyle, 2026-12-17: the frame of the account emails (activation, sign-in code): the Ministry's navy header with a
     teal line and a pill, the message, and a tinted footer. Tables and inline styles only, because mail programs
     (Outlook above all) ignore style sheets; the colours are the "moh" theme's, written out for the same reason. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>{{ $subject }}</title>
</head>
<body style="margin:0;padding:0;background-color:#e1e5f2;color:#022b3a;font-family:'Segoe UI',Arial,Helvetica,sans-serif;-webkit-text-size-adjust:100%;">
<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;">@yield('preview')</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#e1e5f2" style="background-color:#e1e5f2;">
    <tr>
        <td align="center" style="padding:32px 12px;">
            <!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="max-width:600px;background-color:#ffffff;border:1px solid #bfdbf7;border-radius:12px;border-collapse:separate;overflow:hidden;">
                <tr>
                    <td bgcolor="#022b3a" style="background-color:#022b3a;border-bottom:4px solid #1f7a8c;padding:24px 28px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                            <tr>
                                <td align="left" valign="middle" style="color:#ffffff;">
                                    <div style="font-size:13px;line-height:18px;color:#bfdbf7;">Ministry of Health &middot; Trinidad &amp; Tobago</div>
                                    <div style="padding-top:4px;font-size:18px;line-height:24px;font-weight:bold;color:#ffffff;">{{ config('app.name') }}</div>
                                </td>
                                <td align="right" valign="middle" style="padding-left:12px;">
                                    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                        <tr>
                                            <td bgcolor="#1f7a8c" style="background-color:#1f7a8c;border-radius:999px;padding:5px 12px;font-size:12px;line-height:16px;font-weight:bold;color:#ffffff;white-space:nowrap;">@yield('pill')</td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px 28px 32px;font-size:15px;line-height:24px;color:#022b3a;">
                        <h1 style="margin:0 0 12px;font-size:22px;line-height:30px;font-weight:bold;color:#022b3a;">@yield('heading')</h1>
                        @yield('content')
                    </td>
                </tr>
                <tr>
                    <td bgcolor="#f3f6fb" style="background-color:#f3f6fb;border-top:1px solid #bfdbf7;padding:20px 28px 24px;font-size:13px;line-height:20px;color:#35535f;">
                        @yield('footer')
                    </td>
                </tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td>
    </tr>
</table>
</body>
</html>
