@extends('emails.layout')

@section('preview', "Choose your password to activate your account. The link works once and expires in {$hours} hours.")
@section('pill', 'Activation')
@section('heading', 'Activate Your Account')

@section('content')
    <p style="margin:0 0 20px;">An account has been set up for you. Choose your password to activate it.</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px;border-collapse:separate;">
        <tr>
            <td bgcolor="#eef4fc" style="background-color:#eef4fc;border:1px solid #bfdbf7;border-left:4px solid #1f7a8c;border-radius:8px;padding:14px 18px;font-size:14px;line-height:22px;color:#022b3a;">
                <div><strong>Signing In:</strong> {{ $signIn }}</div>
                <div style="padding-top:8px;"><strong>This Link:</strong> It works once and expires in {{ $hours }} hours.</div>
            </td>
        </tr>
    </table>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td bgcolor="#022b3a" style="background-color:#022b3a;border-radius:8px;">
                <a href="{{ $url }}" style="display:inline-block;padding:13px 26px;font-size:15px;line-height:20px;font-weight:bold;color:#ffffff;text-decoration:none;border:1px solid #022b3a;border-radius:8px;">Activate Your Account</a>
            </td>
        </tr>
    </table>
@endsection

@section('footer')
    <p style="margin:0 0 8px;">If the button does not work, copy this link into your browser:</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="table-layout:fixed;border-collapse:separate;">
        <tr>
            <td bgcolor="#ffffff" style="background-color:#ffffff;border:1px solid #bfdbf7;border-radius:8px;padding:10px 12px;font-family:Consolas,'Courier New',monospace;font-size:12px;line-height:18px;color:#022b3a;word-break:break-all;word-wrap:break-word;">{{ $url }}</td>
        </tr>
    </table>
    <p style="margin:12px 0 0;">If the link has expired, ask your administrator to send a new one.</p>
@endsection
