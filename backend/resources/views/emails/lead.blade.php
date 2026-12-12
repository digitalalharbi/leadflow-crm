<!doctype html>
<html lang="ar" dir="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:Tahoma,'IBM Plex Sans Arabic',Arial,sans-serif;color:#111827;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;">
                <tr>
                    <td dir="auto" style="border-top:5px solid {{ $accent }};padding:18px 24px 6px;">
                        @if($logo)
                            <img src="{{ $logo }}" alt="{{ $company }}" height="40" style="height:40px;width:auto;border:0;">
                        @else
                            <span style="font-size:17px;font-weight:800;color:{{ $accent }};">{{ $company }}</span>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td dir="auto" style="padding:10px 24px 24px;font-size:15px;line-height:1.9;">
                        @if($heading !== '')
                            <h1 dir="auto" style="margin:8px 0 12px;font-size:21px;line-height:1.5;color:#111827;">{{ $heading }}</h1>
                        @endif
                        {!! $bodyHtml !!}
                        @if($buttonHref && $buttonLabel !== '')
                            <p style="margin:22px 0 0;"><a href="{{ $buttonHref }}" style="display:inline-block;background:{{ $accent }};color:#ffffff;text-decoration:none;padding:11px 26px;border-radius:999px;font-size:14px;font-weight:700;">{{ $buttonLabel }}</a></p>
                        @endif
                        @foreach($blocks as $block)
                            @if($block['type'] === 'heading')
                                <h2 dir="auto" style="margin:22px 0 6px;font-size:17px;line-height:1.5;color:#111827;">{{ $block['text'] }}</h2>
                            @elseif($block['type'] === 'text')
                                <p dir="auto" style="margin:14px 0 0;">{!! nl2br(e($block['text']), false) !!}</p>
                            @elseif($block['type'] === 'button')
                                <p style="margin:18px 0 0;"><a href="{{ $block['url'] }}" style="display:inline-block;background:{{ $accent }};color:#ffffff;text-decoration:none;padding:11px 26px;border-radius:999px;font-size:14px;font-weight:700;">{{ $block['text'] }}</a></p>
                            @elseif($block['type'] === 'image')
                                <p style="margin:18px 0 0;"><img src="{{ $block['url'] }}" alt="{{ $block['text'] }}" width="100%" style="max-width:100%;height:auto;border:0;border-radius:12px;"></p>
                            @else
                                <hr style="margin:20px 0 0;border:0;border-top:1px solid #e5e7eb;">
                            @endif
                        @endforeach
                    </td>
                </tr>
                @if($footerHtml)
                    <tr><td dir="auto" style="padding:12px 24px;border-top:1px solid #e5e7eb;color:#888888;font-size:12px;">{!! $footerHtml !!}</td></tr>
                @endif
            </table>
        </td>
    </tr>
</table>
</body>
</html>
