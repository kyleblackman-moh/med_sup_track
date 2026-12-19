{{--
    The request letter PDF (App\Letters\RequestLetter). Rendered by dompdf, so
    plain CSS 2.1 and tables only: no flexbox, grid or web fonts. Every string
    comes built from RequestLetter::data(); this file only lays it out.
    Kyle, 2026-11-27: numbered sections (letters/partials/blocks). Kyle, 2026-11-30:
    the plain letter (Change of Manufacturer/Country of Origin) prints its body unnumbered. The annex is
    its own landscape document (letters/annex) unless $annexInline.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $letter['subject'] }}</title>
<style>
    {{-- Kyle, 2026-12-08: no coloured band, so an even 72pt left margin. --}}
    @page { margin: 54pt 54pt 64pt 72pt; }
    @include('letters.partials.styles')
    .template-line { margin: -30pt 0 18pt 0; font-size: 9pt; color: #555; }
    .lines p, .lines div { margin: 0; }
    .subject { font-weight: bold; }
    .close { margin-top: 14pt; page-break-inside: avoid; }
    .close .organisation { font-weight: bold; }
    .signature { height: 42pt; }
    .attach { margin-top: 14pt; }
    .annex { page-break-before: always; }
    .footer { bottom: -46pt; }
</style>
</head>
<body>
    @if ($letter['footer'] !== '')
        <div class="footer">{{ $letter['footer'] }}</div>
    @endif
    {{-- Kyle, 2026-12-08: no colour band, no vendor letterhead and no draft watermark; one plain line. --}}
    <div class="template-line">{{ $letter['template_line'] }}</div>

    <p>{{ $letter['date'] }}</p>

    <div class="lines">
        @foreach ($letter['recipient'] as $line)
            <div>{{ $line }}</div>
        @endforeach
    </div>
    <p></p>

    <p>{{ $letter['salutation'] }}</p>

    <p class="subject">{{ $letter['subject'] }}</p>

    @if ($letter['plain'])
        {{-- Kyle, 2026-11-30: Change of Manufacturer/Country of Origin: plain paragraphs, as the team's letter. --}}
        @include('letters.partials.blocks', ['blocks' => $letter['body']])
    @else
        @foreach ($letter['sections'] as $section)
            <h2 class="section">{{ $section['number'] }}. {{ $section['title'] }}</h2>
            @include('letters.partials.blocks', ['blocks' => $section['blocks']])
        @endforeach
    @endif

    <div class="close">
        @unless ($letter['plain'])
            <p>Submitted for your consideration and approval.</p>
        @endunless
        <p>Yours faithfully,</p>
        <p class="organisation">{{ $letter['close']['organisation'] }}</p>
        <div class="signature"></div>
        <div class="lines">
            @foreach (['name', 'title', 'division'] as $key)
                @if ($letter['close'][$key])
                    <div>{{ $letter['close'][$key] }}</div>
                @endif
            @endforeach
        </div>
    </div>

    {{-- The uploaded documents follow the letter as pages. Only one that could not be appended is listed. --}}
    {{-- The plain letter lists every document in its body ("Please find attached the following:"). --}}
    @if ($letter['attachments'] !== [] && ! $letter['plain'])
        <div class="attach lines">
            <div>/Attach (not appended)</div>
            @foreach ($letter['attachments'] as $doc)
                <div>{{ $doc['title'] }} ({{ $doc['category'] }})</div>
            @endforeach
        </div>
    @endif

    @if ($letter['annex'] && ($annexInline ?? true))
        <div class="annex">
            @include('letters.partials.annex')
        </div>
    @endif
</body>
</html>
