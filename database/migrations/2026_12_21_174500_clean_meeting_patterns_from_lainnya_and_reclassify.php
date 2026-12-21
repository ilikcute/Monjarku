<?php

use App\Models\DomainActivity;
use App\Models\ServiceCategory;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $meetingPatterns = [
            '*.zoom.us',
            '*.zoomgov.com',
            'meet.google.com',
            '*.teams.microsoft.com',
            '*.webex.com',
            '*.whatsapp.net',
            '*.whatsapp.com',
            '*.telegram.org',
            '*.telegram.me',
            '*.telegram.dog',
            '*.t.me',
        ];

        $meeting = ServiceCategory::query()->where('slug', 'meeting-komunikasi')->first();
        if ($meeting) {
            $merged = array_values(array_unique(array_merge(
                is_array($meeting->domain_patterns) ? $meeting->domain_patterns : [],
                $meetingPatterns,
            )));
            $meeting->update(['domain_patterns' => $merged]);
        }

        // Remove legacy meeting/messaging patterns from generic "lainnya" so DB state stays clean.
        $lainnya = ServiceCategory::query()->where('slug', 'lainnya')->first();
        if ($lainnya && is_array($lainnya->domain_patterns)) {
            $removeSet = array_flip(array_map('strtolower', $meetingPatterns));
            $cleaned = array_values(array_filter(
                $lainnya->domain_patterns,
                fn (mixed $p): bool => ! isset($removeSet[strtolower(trim((string) $p))])
            ));
            if ($cleaned !== $lainnya->domain_patterns) {
                $lainnya->update(['domain_patterns' => $cleaned]);
            }
        }

        if (! $meeting) {
            return;
        }

        // Reclassify active & historical meeting/messaging sessions that were promoted into "download-besar" or left in "lainnya".
        DomainActivity::query()
            ->where('service_category_id', '!=', $meeting->id)
            ->where(function ($q) use ($meetingPatterns) {
                foreach ($meetingPatterns as $pattern) {
                    $base = str_starts_with($pattern, '*.') ? substr($pattern, 2) : $pattern;
                    $q->orWhere('domain', $base)
                        ->orWhere('domain', 'like', "%.{$base}");
                }
                $q->orWhere('domain', 'like', 'whatsapp%');
            })
            ->update(['service_category_id' => $meeting->id]);
    }

    public function down(): void
    {
        // Data cleanup & reclassification only; nothing destructive to roll back.
    }
};
