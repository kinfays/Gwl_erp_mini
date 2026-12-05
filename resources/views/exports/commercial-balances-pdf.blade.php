{{--
    The Commercial Breakdown tab as an A4 landscape PDF (Dompdf). $report is CommercialExportService::balancesPdf(): every word
    and figure is already written out there; this view only places the arrays. Dompdf has no flexbox, grid or CSS variables, so
    each section is a two-cell table (data left, chart right) with literal colours, and the charts are SVG images drawn server
    side. No customer name or account number is in the payload.
--}}
<!DOCTYPE html>
<html>
    <head>
        <meta charset="utf-8">
        <title>{{ $report['title'] }}</title>
        <style>
            @page { margin: 22px 24px 28px; }
            body { font-family: DejaVu Sans, Arial, sans-serif; color: #1f2937; font-size: 8px; }
            h1 { font-size: 15px; margin: 0 0 2px; color: #123a6b; }
            h2 { font-size: 10px; margin: 0 0 2px; color: #123a6b; }
            .caption { margin: 0 0 5px; color: #475569; font-size: 7.5px; }
            .meta { margin: 0 0 6px; color: #475569; }
            .meta span { margin-right: 14px; }
            .notice { margin: 0 0 4px; padding: 3px 6px; background: #fff7e6; border: 1px solid #f3d19c; }
            table { border-collapse: collapse; }
            .layout { width: 100%; }
            .layout > tbody > tr > td { vertical-align: top; padding: 0; }
            .box { border: 1px solid #d6e0ec; border-radius: 4px; padding: 6px 8px; margin-bottom: 8px; page-break-inside: avoid; }
            .data { width: 100%; }
            .data th, .data td { border: 1px solid #c9d3df; padding: 2px 4px; }
            .data th { background: #edf2f7; font-weight: bold; font-size: 7px; text-align: left; }
            .data td.num, .data th.num { text-align: right; }
            .bold td { font-weight: bold; background: #f8fafc; }
            .chart-title { font-weight: bold; color: #334155; font-size: 7.5px; margin: 0 0 3px; }
            .legend span { margin-right: 8px; }
            .swatch { display: inline-block; width: 8px; height: 8px; margin-right: 3px; }
            .notes p { margin: 0 0 2px; color: #475569; font-size: 7px; }
        </style>
    </head>
    <body>
        <h1>{{ $report['title'] }}</h1>
        <p class="meta">
            @foreach ($report['meta'] as $label => $value)
                <span><strong>{{ $label }}:</strong> {{ $value }}</span>
            @endforeach
        </p>
        @foreach ($report['notices'] as $notice)
            <p class="notice">{{ $notice }}</p>
        @endforeach

        @foreach ($report['sections'] as $section)
            <div class="box">
                <h2>{{ $section['title'] }}</h2>
                <p class="caption">{{ $section['sentence'] }}</p>
                <table class="layout">
                    <tr>
                        <td style="width: 60%; padding-right: 8px;">
                            <table class="data">
                                <thead>
                                    <tr>
                                        @foreach ($section['headings'] as $i => $heading)
                                            <th class="{{ $i === 0 ? '' : 'num' }}">{{ $heading }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($section['rows'] as $row)
                                        <tr class="{{ $row['bold'] ? 'bold' : '' }}">
                                            @foreach ($row['cells'] as $i => $cell)
                                                <td class="{{ $i === 0 ? '' : 'num' }}">{{ $cell }}</td>
                                            @endforeach
                                        </tr>
                                    @empty
                                        <tr><td colspan="{{ count($section['headings']) }}">Nothing to show for this month.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </td>
                        <td style="width: 40%;">
                            @if ($section['svg'])
                                <p class="chart-title">{{ $section['chart_title'] }}</p>
                                <img src="{{ $section['svg'] }}" style="width: {{ $section['legend'] !== [] ? '150px' : '100%' }};" alt="">
                                @if ($section['legend'] !== [])
                                    <p class="legend">
                                        @foreach ($section['legend'] as $item)
                                            <span><span class="swatch" style="background: {{ $item['colour'] }};"></span>{{ $item['label'] }} ({{ $item['text'] }})</span>
                                        @endforeach
                                    </p>
                                @endif
                            @endif
                        </td>
                    </tr>
                </table>
            </div>
        @endforeach

        <div class="notes">
            @foreach ($report['notes'] as $note)
                <p>{{ $note }}</p>
            @endforeach
        </div>
    </body>
</html>
