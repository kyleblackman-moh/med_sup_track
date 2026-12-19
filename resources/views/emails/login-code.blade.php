@extends('emails.layout')

@section('preview', "Use your code to finish signing in. It works once, for {$minutes} ".($minutes === 1 ? 'minute.' : 'minutes.'))
@section('pill', 'Sign-In Code')
@section('heading', 'Your Sign-In Code')

@section('content')
    <p style="margin:0 0 20px;">Use this code to finish signing in.</p>

    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;">
        <tr>
            <td align="center" bgcolor="#eef4fc" style="background-color:#eef4fc;border:1px solid #bfdbf7;border-radius:8px;padding:22px 12px;">
                {{-- One piece of text, so a double click selects the whole code; the gaps are letter spacing. --}}
                <div style="font-family:Consolas,'Courier New',monospace;font-size:36px;line-height:44px;font-weight:bold;letter-spacing:8px;padding-left:8px;color:#022b3a;">{{ $code }}</div>
                <div style="padding-top:10px;font-size:14px;line-height:20px;color:#35535f;">Works once. Expires in <strong style="color:#022b3a;">{{ $minutes }} {{ $minutes === 1 ? 'minute' : 'minutes' }}</strong>, at {{ $until }} (Port of Spain time).</div>
            </td>
        </tr>
    </table>
@endsection

@section('footer')
    <p style="margin:0;"><strong style="color:#022b3a;">Didn't try to sign in?</strong> Someone may know your password. Change it and tell ICT. Never share this code: ICT will not ask you for it.</p>
@endsection
