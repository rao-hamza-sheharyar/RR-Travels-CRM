<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiTravelAssistant
{
    private const MONTH_PATTERN = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*';

    public function analyze(
        WhatsappConversation $conversation,
        array $messages
    ): array {
        $transcript = $this->transcript($messages);

        // Verified mode intentionally does not allow a language model
        // to invent or expand factual customer requirements.
        return $this->fallbackAnalysis(
            $conversation,
            $transcript
        );
    }

    private function transcript(array $messages): string
    {
        return collect($messages)
            ->map(fn ($message) => strtoupper((string) ($message['direction'] ?? 'message')).': '.trim((string) ($message['body'] ?? '')))
            ->filter(fn ($line) => trim($line) !== ':')
            ->take(-50)
            ->implode("\n");
    }

    private function fallbackAnalysis(
        WhatsappConversation $conversation,
        string $transcript
    ): array {
        $destinations = $this->extractDestinations(
            $transcript
        );
        $dates = $this->extractDates($transcript);
        $passengers = $this->extractPassengerCount(
            $transcript
        );
        $budget = $this->extractBudget($transcript);

        $customer =
            $conversation->customer_name
            ?: $conversation->phone;

        $knownFacts = [];

        if ($destinations !== []) {
            $knownFacts[] =
                'destination '.implode(', ', $destinations);
        }

        if ($dates !== []) {
            $knownFacts[] =
                'travel date '.implode(', ', $dates);
        }

        if ($passengers !== null) {
            $knownFacts[] =
                $passengers.' passenger'
                .($passengers === 1 ? '' : 's');
        }

        if ($budget !== '') {
            $knownFacts[] = 'budget '.$budget;
        }

        $missing = [];

        if ($destinations === []) {
            $missing[] = 'destination';
        }

        if ($dates === []) {
            $missing[] = 'travel dates';
        }

        if ($passengers === null) {
            $missing[] = 'passenger count';
        }

        if ($budget === '') {
            $missing[] = 'budget';
        }

        $factCount = count($knownFacts);
        $missingText = $this->humanList($missing);
        $knownText = $this->humanList($knownFacts);

        $summary = $factCount === 0
            ? "{$customer}'s current live WhatsApp messages "
                ."do not yet contain confirmed travel "
                ."requirements."
            : "{$customer}'s current live WhatsApp enquiry "
                ."confirms {$knownText}.";

        $intent = preg_match(
            '/(?:umrah|hajj)/i',
            $transcript
        )
            ? 'Umrah enquiry'
            : ($factCount > 0
                ? 'Travel enquiry'
                : 'Not detected yet');

        if ($factCount === 0) {
            $replyDraft =
                "Hi {$customer}, thank you for contacting "
                ."RR Travels. Please share your destination, "
                ."travel dates, number of passengers and budget "
                ."so we can check suitable options for you.";

            $followUpDraft =
                "Hi {$customer}, just following up on your "
                ."RR Travels enquiry. Please share your "
                ."destination, travel dates, passenger count "
                ."and budget when convenient so we can assist.";
        } elseif ($missing !== []) {
            $replyDraft =
                "Hi {$customer}, thank you for the details. "
                ."We have noted {$knownText}. Please confirm "
                ."{$missingText} so we can check the best "
                ."available options for you.";

            $followUpDraft =
                "Hi {$customer}, just following up on your "
                ."travel enquiry. We have noted {$knownText}. "
                ."Please send {$missingText} so we can continue.";
        } else {
            $replyDraft =
                "Hi {$customer}, thank you for the complete "
                ."details. We have noted {$knownText}. "
                ."We will check suitable options and update "
                ."you shortly.";

            $followUpDraft =
                "Hi {$customer}, just following up on your "
                ."travel enquiry for {$knownText}. Would you "
                ."like us to prepare updated options?";
        }

        $nextAction = $missing !== []
            ? 'Ask customer for '.$missingText
            : 'Prepare suitable travel options';

        $confidence = match (true) {
            $factCount >= 4 => 'High',
            $factCount >= 1 => 'Medium',
            default => 'Low',
        };

        return $this->normalize([
            'summary' => $summary,
            'intent' => $intent,
            'travel_dates' => $dates,
            'destinations' => $destinations,
            'passenger_count' => $passengers,
            'budget' => $budget,
            'follow_up_tasks' => [
                [
                    'title' => $nextAction,
                    'due_date' =>
                        now()->addDay()->toDateString(),
                    'priority' =>
                        $factCount >= 3
                            ? 'High'
                            : 'Medium',
                ],
            ],
            'reply_draft' => $replyDraft,
            'follow_up_draft' => $followUpDraft,
            'sentiment' => 'Neutral',
            'confidence' => $confidence,
        ], 'verified_rules');
    }

    private function normalize(
        array $data,
        string $source
    ): array {
        $tasks = collect(
            $data['follow_up_tasks'] ?? []
        )
            ->map(function ($task) {
                if (is_string($task)) {
                    return [
                        'title' => $task,
                        'due_date' =>
                            now()->addDay()->toDateString(),
                        'priority' => 'Medium',
                    ];
                }

                return [
                    'title' => (string) (
                        $task['title']
                        ?? 'Review customer enquiry'
                    ),
                    'due_date' => $this->dateOrDefault(
                        $task['due_date'] ?? null
                    ),
                    'priority' => in_array(
                        $task['priority'] ?? '',
                        ['Low', 'Medium', 'High'],
                        true
                    )
                        ? $task['priority']
                        : 'Medium',
                ];
            })
            ->filter(
                fn ($task) =>
                    trim($task['title']) !== ''
            )
            ->values()
            ->all();

        return [
            'summary' => (string) (
                $data['summary']
                ?? 'No verified information detected yet.'
            ),
            'intent' => (string) (
                $data['intent']
                ?? 'Not detected yet'
            ),
            'travel_dates' => array_values(
                array_filter(
                    (array) (
                        $data['travel_dates'] ?? []
                    )
                )
            ),
            'destinations' => array_values(
                array_filter(
                    (array) (
                        $data['destinations'] ?? []
                    )
                )
            ),
            'passenger_count' =>
                $data['passenger_count'] ?? null,
            'lead_score' => (string) (
                $data['lead_score']
                ?? $this->leadScore($data)
            ),
            'budget' => (string) (
                $data['budget'] ?? ''
            ),
            'follow_up_tasks' => $tasks,
            'reply_draft' => trim(
                (string) (
                    $data['reply_draft'] ?? ''
                )
            ),
            'follow_up_draft' => trim(
                (string) (
                    $data['follow_up_draft'] ?? ''
                )
            ),
            'sentiment' => (string) (
                $data['sentiment'] ?? 'Neutral'
            ),
            'confidence' => (string) (
                $data['confidence'] ?? 'Low'
            ),
            'source' => $source,
        ];
    }

    private function humanList(array $items): string
    {
        $items = array_values(
            array_filter(
                array_map(
                    fn ($item) =>
                        trim((string) $item),
                    $items
                )
            )
        );

        if ($items === []) {
            return '';
        }

        if (count($items) === 1) {
            return $items[0];
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }

    private function extractDates(string $text): array
    {
        $monthPattern = self::MONTH_PATTERN;
        $rangePattern = '/\b(\d{1,2}\s+'.$monthPattern.')(?:\s*(?:to|until|till|-)\s*)(\d{1,2}\s+'.$monthPattern.')\b/i';
        preg_match_all($rangePattern, $text, $rangeMatches, PREG_SET_ORDER);

        if (! empty($rangeMatches)) {
            $range = collect($rangeMatches)
                ->map(fn (array $match) => $this->normalizeDateRange($match[1], $match[2]))
                ->filter()
                ->last();

            return $range ? [$range] : [];
        }

        preg_match_all('/\b(?:\d{4}-\d{2}-\d{2}|\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4}|\d{1,2}\s+'.$monthPattern.'|'.$monthPattern.'\s+\d{1,2})\b/i', $text, $matches);

        $date = collect($matches[0] ?? [])
            ->map('trim')
            ->filter()
            ->last();

        return $date ? [$date] : [];
    }

    private function extractDestinations(string $text): array
    {
        $patterns = [
            '/\bdestination\s+([a-z][a-z\s-]{1,40}?)(?=\s+(?:date|dates|on|from|to|passengers?|pax|budget|under|around)\b|[.,]|$)/i',
            '/\b(?:going|travel(?:ling)?|trip)\s+to\s+([a-z][a-z\s-]{1,40}?)(?=\s+(?:date|dates|on|from|to|passengers?|pax|budget|under|around)\b|[.,]|$)/i',
            '/\bfrom\s+[a-z][a-z\s-]{1,40}?\s+to\s+([a-z][a-z\s-]{1,40}?)(?=\s+(?:date|dates|on|from|passengers?|pax|budget|under|around)\b|[.,]|$)/i',
        ];

        $matches = [];

        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $text, $found);
            $matches = [...$matches, ...((array) ($found[1] ?? []))];
        }

        return collect($matches)
            ->map(fn ($value) => $this->normalizeDestination($value))
            ->filter()
            ->unique()
            ->take(-1)
            ->values()
            ->all();
    }

    private function extractPassengerCount(string $text): ?int
    {
        preg_match_all('/\b(\d{1,2})\s*(?:passengers|passenger|pax|adults|adult|children|child|kids|people|persons|tickets)\b|\b(?:passengers|passenger|pax|adults|adult|children|child|kids|people|persons|tickets)\s*[:\-]?\s*(\d{1,2})\b/i', $text, $matches);

        $counts = array_merge($matches[1] ?? [], $matches[2] ?? []);
        $counts = array_values(array_filter($counts, fn ($value) => $value !== null && $value !== ''));

        if ($counts === []) {
            return null;
        }

        return (int) last($counts);
    }

    private function extractBudget(string $text): string
    {
        $patterns = [
            '/\bbudget\b[^0-9a-zA-Z]{0,3}([0-9][0-9,]*(?:\.\d{1,2})?)\s*(€|euro|euros|gbp|pound|pounds|rs|pkr|\$|usd)\b/i',
            '/\bbudget\b[^0-9a-zA-Z]{0,3}(€|euro|euros|gbp|pound|pounds|rs|pkr|\$|usd)\s*([0-9][0-9,]*(?:\.\d{1,2})?)/i',
            '/\b(€|euro|euros|gbp|pound|pounds|rs|pkr|\$|usd)\s*([0-9][0-9,]*(?:\.\d{1,2})?)\b/i',
            '/\b([0-9][0-9,]*(?:\.\d{1,2})?)\s*(€|euro|euros|gbp|pound|pounds|rs|pkr|usd)\b/i',
        ];

        foreach ($patterns as $pattern) {
            if (! preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) || empty($matches)) {
                continue;
            }

            $match = end($matches);
            $first = trim((string) ($match[1] ?? ''));
            $second = trim((string) ($match[2] ?? ''));

            if (preg_match('/^[0-9]/', $first)) {
                return trim(strtolower($first.' '.$second));
            }

            return trim(strtolower($second.' '.$first));
        }

        return '';
    }

    private function dateOrDefault(mixed $value): string
    {
        try {
            return $value ? Carbon::parse($value)->toDateString() : now()->addDay()->toDateString();
        } catch (Throwable) {
            return now()->addDay()->toDateString();
        }
    }

    public function extractLeadData(string $message): array
    {
        $destinations = $this->extractDestinations($message);
        $dates = $this->extractDates($message);
        $passengers = $this->extractPassengerCount($message);
        $budget = $this->extractBudget($message);
        $data = [
            'destination' => $destinations[0] ?? null,
            'passenger_count' => $passengers,
            'travel_date_text' => $dates[0] ?? null,
            'travel_date' => $this->parseTravelDate($dates[0] ?? null),
            'budget' => $budget,
        ];

        return [
            ...$data,
            'lead_score' => $this->leadScore([
                'destinations' => $destinations,
                'travel_dates' => $dates,
                'passenger_count' => $passengers,
                'budget' => $budget,
            ]),
        ];
    }

    private function leadScore(array $data): string
    {
        $points = 0;
        $points += count((array) ($data['destinations'] ?? [])) > 0 ? 35 : 0;
        $points += count((array) ($data['travel_dates'] ?? [])) > 0 ? 30 : 0;
        $points += ! empty($data['passenger_count']) ? 25 : 0;
        $points += ! empty($data['budget']) ? 10 : 0;

        return $points >= 75 ? 'High' : ($points >= 40 ? 'Medium' : 'Low');
    }

    private function parseTravelDate(?string $date): ?string
    {
        if (! $date || str_contains(strtolower($date), ' to ')) {
            return null;
        }

        try {
            return Carbon::parse($date)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeDestination(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value, " .,\n\r\t"));

        return str($value)->title()->value();
    }

    private function normalizeDateRange(string $start, string $end): string
    {
        $start = str($start)->lower()->replaceMatches('/\s+/', ' ')->trim()->title()->value();
        $end = str($end)->lower()->replaceMatches('/\s+/', ' ')->trim()->title()->value();

        return trim($start.' to '.$end);
    }
}
