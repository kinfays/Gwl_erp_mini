{{--
    The Commercial Dashboard as an A4 landscape PDF (Dompdf). $report is CommercialExportService::dashboard(): every word and
    figure is already written out there; this view only places the arrays. Dompdf has no flexbox, grid or CSS variables, so the
    page is tables with fixed widths and literal colours, and the charts are SVG images drawn server side.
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
            h2 { font-size: 9.5px; margin: 0 0 1px; color: #123a6b; }
            .caption { margin: 0 0 4px; color: #6b7280; font-size: 7.5px; }
            .meta { margin: 0 0 6px; color: #475569; }
            .meta span { margin-right: 14px; }
            .notice { margin: 0 0 4px; padding: 3px 6px; background: #fff7e6; border: 1px solid #f3d19c; }
            table { border-collapse: collapse; }
            .layout { width: 100%; }
            .layout > tbody > tr > td { vertical-align: top; padding: 0; }
            .box { border: 1px solid #d6e0ec; border-radius: 4px; padding: 6px 8px; page-break-inside: avoid; }
            .cards td.card { width: 25%; padding: 3px; }
            .card-inner { background: #e3eefa; border: 1px solid #c3d6ee; border-radius: 4px; padding: 5px 6px; height: 54px; }
            .card-label { font-weight: bold; color: #334155; font-size: 7.5px; }
            .card-value { font-size: 15px; font-weight: bold; color: #0f172a; }
            .card-arrow { font-weight: bold; font-size: 8px; }
            .card-text { color: #475569; font-size: 7px; }
            .data { width: 100%; }
            .data th, .data td { border: 1px solid #c9d3df; padding: 2px 4px; }
            .data th { background: #edf2f7; font-weight: bold; font-size: 7px; text-align: left; }
            .data td.num, .data th.num { text-align: right; }
            .data td.heat { text-align: center; font-weight: bold; }
            .bold td, .bold th { font-weight: bold; }
            .legend span { margin-right: 10px; }
            .swatch { display: inline-block; width: 9px; height: 9px; margin-right: 3px; }
            .notes p { margin: 0 0 2px; color: #475569; font-size: 7px; }
            .break { page-break-before: always; }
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

        {{-- The cards, four across. --}}
        <table class="layout cards">
            @foreach (array_chunk($report['cards'], 4) as $row)
                <tr>
                    @foreach ($row as $card)
                        <td class="card">
                            <div class="card-inner">
                                <table style="width: 100%;">
                                    <tr>
                                        @if ($card['icon'])
                                            <td style="width: 30px; vertical-align: top;"><img src="{{ $card['icon'] }}" width="26" height="26" alt=""></td>
                                        @endif
                                        <td style="vertical-align: top;">
                                            <div class="card-label">{{ $card['label'] }}</div>
                                            <div><span class="card-value">{{ $card['value'] }}</span> <span class="card-arrow" style="color: {{ $card['arrow_colour'] }};">{{ $card['arrow'] }}</span></div>
                                            <div class="card-text">{{ $card['text'] }}</div>
                                            @if ($card['comparison'])
                                                <div class="card-text">{{ $card['comparison'] }}</div>
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </td>
                    @endforeach
                    @for ($i = count($row); $i < 4; $i++)
                        <td class="card"></td>
                    @endfor
                </tr>
            @endforeach
        </table>

        {{-- Billing and collection by month; billing by customer group. --}}
        <table class="layout" style="margin-top: 6px;">
            <tr>
                <td style="width: 68%; padding-right: 6px;">
                    <div class="box">
                        <h2>{{ $report['trend']['title'] }}</h2>
                        <p class="caption">{{ $report['trend']['caption'] }}</p>
                        <p class="legend">
                            @foreach ($report['trend']['legend'] as $item)
                                <span><span class="swatch" style="background: {{ $item['colour'] }};"></span>{{ $item['label'] }}{{ $item['dashed'] ? ' (dashed)' : '' }}</span>
                            @endforeach
                        </p>
                        <img src="{{ $report['trend']['svg'] }}" style="width: 100%;" alt="">
                        <table class="data" style="margin-top: 3px;">
                            <tr>
                                @foreach ($report['trend']['table']['headings'] as $i => $heading)
                                    <th @class(['num' => $i > 0])>{{ $heading }}</th>
                                @endforeach
                            </tr>
                            @foreach ($report['trend']['table']['rows'] as $row)
                                <tr>
                                    @foreach ($row as $i => $cell)
                                        <td @class(['num' => $i > 0])>{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </td>
                <td style="width: 32%;">
                    <div class="box">
                        <h2>{{ $report['groups']['title'] }}</h2>
                        <p class="caption">{{ $report['groups']['caption'] }}</p>
                        <div style="text-align: center;"><img src="{{ $report['groups']['svg'] }}" width="150" height="150" alt=""></div>
                        <table class="data" style="margin-top: 4px;">
                            @foreach ($report['groups']['rows'] as $row)
                                <tr>
                                    <td><span class="swatch" style="background: {{ $row['colour'] }};"></span>{{ $row['label'] }}</td>
                                    <td class="num"><strong>{{ $row['billing'] }}</strong></td>
                                    <td class="num">{{ $row['share'] }}</td>
                                    <td class="num">{{ $row['collected'] }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        {{-- Page 2: ages and efficiency, heat table, summary and ranking. --}}
        <div class="break"></div>
        @if ($report['ages'] || $report['efficiency'])
            <table class="layout">
                <tr>
                    @foreach (array_values(array_filter([$report['ages'], $report['efficiency']])) as $i => $block)
                        <td style="width: 50%; {{ $i === 0 ? 'padding-right: 6px;' : '' }}">
                            <div class="box">
                                <h2>{{ $block['title'] }}</h2>
                                <p class="caption">{{ $block['caption'] }}</p>
                                <img src="{{ $block['svg'] }}" style="width: 100%;" alt="">
                            </div>
                        </td>
                    @endforeach
                    @if (count(array_filter([$report['ages'], $report['efficiency']])) === 1)
                        <td style="width: 50%;"></td>
                    @endif
                </tr>
            </table>
        @endif

        <div class="box" style="margin-top: 6px;">
            <h2>{{ $report['heat']['title'] }}</h2>
            <p class="caption">{{ $report['heat']['caption'] }}</p>
            <table class="data">
                <tr>
                    @foreach ($report['heat']['headings'] as $i => $heading)
                        <th @class(['num' => $i > 0]) @if ($i > 0) style="text-align: center;" @endif>{{ $heading }}</th>
                    @endforeach
                </tr>
                @foreach ($report['heat']['rows'] as $row)
                    <tr @class(['bold' => $row['bold']])>
                        <td>{{ $row['name'] }}</td>
                        @foreach ($row['cells'] as $cell)
                            <td class="heat" style="background: {{ $cell['fill'] }};">{{ $cell['text'] }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
            <p class="legend" style="margin-top: 3px;">
                @foreach ($report['heat']['legend'] as $band)
                    <span><span class="swatch" style="background: {{ $band['fill'] }}; border: 1px solid #c9d3df;"></span>{{ $band['label'] }}</span>
                @endforeach
                <span><span class="swatch" style="background: #ffffff; border: 1px solid #c9d3df;"></span>Not uploaded</span>
            </p>
        </div>

        <table class="layout" style="margin-top: 6px;">
            <tr>
                <td style="width: {{ $report['ranking'] ? '66%' : '100%' }}; {{ $report['ranking'] ? 'padding-right: 6px;' : '' }}">
                    <div class="box">
                        <h2>{{ $report['summary']['title'] }}</h2>
                        <p class="caption">{{ $report['summary']['caption'] }}</p>
                        <table class="data">
                            <tr>
                                @foreach ($report['summary']['headings'] as $i => $heading)
                                    <th @class(['num' => $i > 0])>{{ $heading }}</th>
                                @endforeach
                            </tr>
                            @foreach ($report['summary']['rows'] as $row)
                                <tr @class(['bold' => $row['bold']])>
                                    @foreach ($row['cells'] as $i => $cell)
                                        <td @class(['num' => $i > 0])>{{ $cell }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </table>
                    </div>
                </td>
                @if ($report['ranking'])
                    <td style="width: 34%;">
                        <div class="box">
                            <h2>{{ $report['ranking']['title'] }}</h2>
                            <p class="caption">{{ $report['ranking']['caption'] }}</p>
                            @if ($report['ranking']['sentence'])
                                <p><strong>{{ $report['ranking']['sentence'] }}</strong></p>
                            @endif
                            <table class="data">
                                <tr><th class="num">Rank</th><th>District</th><th class="num">Collection (GH¢)</th><th class="num">Efficiency</th></tr>
                                @foreach ($report['ranking']['rows'] as $row)
                                    <tr @class(['bold' => $row['bold']])>
                                        <td class="num">{{ $row['rank'] }}</td>
                                        <td>{{ $row['name'] }}</td>
                                        <td class="num">{{ $row['actual'] }}</td>
                                        <td class="num">{{ $row['efficiency'] }}</td>
                                    </tr>
                                @endforeach
                            </table>
                        </div>
                    </td>
                @endif
            </tr>
        </table>

        <div class="notes" style="margin-top: 6px;">
            @foreach ($report['notes'] as $note)
                <p>{{ $note }}</p>
            @endforeach
        </div>
    </body>
</html>
