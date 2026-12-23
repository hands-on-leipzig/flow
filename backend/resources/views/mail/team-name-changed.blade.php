@extends('mail.layout')

@section('preheader')
    Der Regionalpartner hat den Namen deines Teams in {{ $teamName }} geändert.
@endsection

@section('eyebrow')
    Teamname
@endsection

@section('headline')
    {{ $eventName }}
@endsection

@section('content')
    <p style="margin:0 0 16px;font-family:{{ $fontStack }};color:#0f172a;">
        Der Regionalpartner hat den Namen deines Teams für diese Veranstaltung geändert.
    </p>
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 0 20px;font-family:{{ $fontStack }};color:#0f172a;">
        @if (trim($previousName) !== '')
            <tr>
                <td style="padding:0 16px 6px 0;color:#64748b;">Bisher</td>
                <td style="padding:0 0 6px;">{{ $previousName }}</td>
            </tr>
        @endif
        <tr>
            <td style="padding:0 16px 0 0;color:#64748b;">Neu</td>
            <td><strong>{{ $teamName }}</strong></td>
        </tr>
    </table>
    <p style="margin:0 0 20px;font-family:{{ $fontStack }};color:#0f172a;">
        Unter diesem Namen erscheint dein Team ab jetzt im Zeitplan und auf den Unterlagen der Veranstaltung.
        Wenn der Name so nicht stimmt, melde dich bitte beim Regionalpartner.
    </p>
    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:0 0 8px;">
        <tr>
            <td bgcolor="#ff7a00" style="background:#ff7a00;border-radius:8px;">
                <a href="{{ $flowUrl }}" style="display:inline-block;padding:12px 18px;font-family:{{ $fontStack }};font-size:15px;font-weight:700;color:#ffffff;text-decoration:none;">
                    In FLOW ansehen
                </a>
            </td>
        </tr>
    </table>
@endsection
