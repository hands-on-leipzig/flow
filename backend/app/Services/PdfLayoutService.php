<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Event logos as data URIs for the print outputs.
 */
class PdfLayoutService
{
    public function buildFooterLogos(int $eventId): array
    {
        $logos = DB::table('logo')
            ->join('event_logo', 'event_logo.logo', '=', 'logo.id')
            ->where('event_logo.event', $eventId)
            ->select('logo.path')
            ->orderBy('event_logo.sort_order')
            ->get();

        $dataUris = [];
        foreach ($logos as $logo) {
            $path = storage_path('app/public/' . $logo->path);
            $uri  = $this->toDataUri($path);
            if ($uri) {
                $dataUris[] = $uri;
            }
        }

        return $dataUris;
    }

    public function toDataUri(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $mime = mime_content_type($path) ?: 'image/png';
        $data = @file_get_contents($path);
        if ($data === false) {
            return null;
        }
        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }
}
