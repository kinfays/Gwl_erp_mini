{{-- An assistant report file (docs/24-agent-platform.md, Reports). Every value is escaped; the text was cleaned by SafeText. --}}
<!DOCTYPE html>
<html>
    <head>
        <meta charset="utf-8">
        <title>{{ $document['title'] }}</title>
        <style>
            @page { margin: 30px 30px 40px; }
            body { font-family: DejaVu Sans, Arial, sans-serif; color:#172234; font-size:9px; }
            h1 { font-size:16px; margin:0 0 3px; }
            h2 { font-size:12px; margin:16px 0 5px; border-bottom:1px solid #d5dde8; padding-bottom:2px; }
            h3 { font-size:9.5px; margin:10px 0 4px; }
            .meta { margin:0 0 8px; color:#475569; font-size:8.5px; }
            .meta span { margin-right:12px; }
            p.text { margin:0 0 6px; line-height:1.4; }
            .cards { width:100%; border-collapse:separate; border-spacing:4px; }
            .cards td { border:1px solid #d5dde8; background:#f8fafc; padding:5px 6px; vertical-align:top; width:33%; }
            .cards .label { color:#475569; font-size:7.5px; }
            .cards .value { font-size:11px; font-weight:bold; margin:1px 0; }
            .cards .detail { color:#475569; font-size:7.5px; }
            table.grid { width:100%; border-collapse:collapse; }
            table.grid th, table.grid td { border:1px solid #b9c4d2; padding:2.5px 4px; text-align:left; vertical-align:top; }
            table.grid th { background:#edf2f7; font-size:7.5px; }
            .notes { margin:4px 0 0; color:#475569; font-size:7.5px; }
            .notes p { margin:0 0 1px; }
            .chart { margin:4px 0; }
            .personal { margin:6px 0; padding:4px 6px; border:1px solid #f0c36d; background:#fff8e6; font-size:8px; }
            .footer { margin-top:18px; color:#475569; font-size:7.5px; border-top:1px solid #d5dde8; padding-top:4px; }
        </style>
    </head>
    <body>
        <h1>{{ $document['title'] }}</h1>
        <p class="meta">
            <span><strong>Module:</strong> {{ $document['module'] }}</span>
            @if ($document['prepared_for'] !== '')
                <span><strong>Prepared for:</strong> {{ $document['prepared_for'] }}</span>
            @endif
            <span><strong>Generated:</strong> {{ $document['generated_at'] }}</span>
        </p>

        @if ($document['personal'])
            <div class="personal">{{ $document['personal_note'] }}</div>
        @endif

        @foreach ($document['sections'] as $section)
            <h2>{{ $section['heading'] }}</h2>

            @foreach ($section['blocks'] as $block)
                @if ($block['type'] === 'text')
                    @foreach (preg_split("/\n{2,}/", $block['text']) as $paragraph)
                        <p class="text">{!! nl2br(e($paragraph)) !!}</p>
                    @endforeach
                @else
                    <h3>{{ $block['title'] }}</h3>

                    @if ($block['cards'] !== [])
                        <table class="cards">
                            @foreach (array_chunk($block['cards'], 3) as $line)
                                <tr>
                                    @foreach ($line as $card)
                                        <td>
                                            <div class="label">{{ $card['label'] ?? '' }}</div>
                                            <div class="value">{{ $card['value'] ?? '—' }}</div>
                                            @if (! empty($card['detail']))
                                                <div class="detail">{{ $card['detail'] }}</div>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </table>
                    @endif

                    @php($svg = $chart($block['chart']))
                    @if ($svg)
                        <div class="chart"><img src="{{ $svg }}" style="max-width:100%;" alt=""></div>
                    @endif

                    @if ($block['columns'] !== [])
                        <table class="grid">
                            <thead>
                                <tr>
                                    @foreach ($block['columns'] as $column)
                                        <th>{{ $column }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($block['rows'] as $row)
                                    <tr>
                                        @foreach ($row as $cell)
                                            <td>{{ $cell ?? '—' }}</td>
                                        @endforeach
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ count($block['columns']) }}">Nothing to show.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    @endif

                    @if ($block['notes'] !== [])
                        <div class="notes">
                            @foreach ($block['notes'] as $note)
                                <p>{{ $note }}</p>
                            @endforeach
                        </div>
                    @endif
                @endif
            @endforeach
        @endforeach

        <div class="footer">{{ $document['footer'] }}</div>
    </body>
</html>
