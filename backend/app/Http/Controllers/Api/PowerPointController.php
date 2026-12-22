<?php

namespace App\Http\Controllers\Api;

use App\Helpers\FlowFilename;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Pptx\PptxEventData;
use App\Pptx\PptxTemplateFiller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PowerPoint probe (FLOW-1627): an admin fills a prepared template or an uploaded file
 * for the event. Prepared templates (at most five) are plain files on the local disk.
 */
class PowerPointController extends Controller
{
    public const TEMPLATE_DIR = 'pptx-vorlagen';

    public const MAX_TEMPLATES = 5;

    public function __construct(
        private readonly PptxEventData $data,
        private readonly PptxTemplateFiller $filler,
    ) {}

    public function placeholders(Request $request, int $eventId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $event = Event::findOrFail($eventId);

        $lists = array_map(fn (array $list) => [
            'title' => $list['title'],
            'prefix' => $list['prefix'],
            'count' => count($list['items']),
            'fields' => array_map(fn (array $field) => [
                ...$field,
                'example' => (string) ($list['items'][0][$field['field']] ?? ''),
            ], $list['fields']),
        ], $this->data->lists($event));

        $images = array_map(fn (array $image) => [
            'key' => $image['key'],
            'label' => $image['label'],
            'previews' => array_column($image['files'], 'preview'),
        ], $this->data->images($event));

        return response()->json([
            'groups' => $this->data->groups($event),
            'lists' => $lists,
            'images' => $images,
            'conditions' => $this->data->conditions($event),
        ]);
    }

    public function fill(Request $request, int $eventId): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $file = $request->file('template');
        if ($error = $this->uploadError($file)) {
            return $error;
        }

        return $this->fillFile(
            $file->getRealPath(),
            pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            Event::findOrFail($eventId),
        );
    }

    public function templates(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        return response()->json([
            'templates' => $this->templateList(),
            'max' => self::MAX_TEMPLATES,
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $file = $request->file('template');
        if ($error = $this->uploadError($file)) {
            return $error;
        }

        $name = $this->cleanName($file->getClientOriginalName());
        $exists = $this->disk()->exists(self::TEMPLATE_DIR.'/'.$name);
        if (! $exists && count($this->templateList()) >= self::MAX_TEMPLATES) {
            return response()->json([
                'error' => 'Es sind schon '.self::MAX_TEMPLATES.' Vorlagen abgelegt. Bitte erst eine löschen.',
            ], 422);
        }

        $zip = new \ZipArchive;
        if ($zip->open($file->getRealPath()) !== true || $zip->locateName('ppt/presentation.xml') === false) {
            return response()->json(['error' => 'Die Datei ist keine PowerPoint-Präsentation (.pptx).'], 422);
        }
        $zip->close();

        $this->disk()->putFileAs(self::TEMPLATE_DIR, $file, $name);

        return response()->json([
            'name' => $name,
            'replaced' => $exists,
            'templates' => $this->templateList(),
        ]);
    }

    public function deleteTemplate(Request $request, string $name): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $path = $this->templatePath($name);
        if (! $path) {
            return response()->json(['error' => 'Diese Vorlage gibt es nicht.'], 404);
        }
        $this->disk()->delete($path);

        return response()->json(['templates' => $this->templateList()]);
    }

    public function downloadTemplate(Request $request, string $name): JsonResponse|StreamedResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $path = $this->templatePath($name);
        if (! $path) {
            return response()->json(['error' => 'Diese Vorlage gibt es nicht.'], 404);
        }

        return $this->disk()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ]);
    }

    public function fillTemplate(Request $request, int $eventId, string $name): JsonResponse
    {
        if ($denied = $this->denyUnlessAdmin($request)) {
            return $denied;
        }

        $path = $this->templatePath($name);
        if (! $path) {
            return response()->json(['error' => 'Diese Vorlage gibt es nicht.'], 404);
        }

        return $this->fillFile(
            $this->disk()->path($path),
            pathinfo($name, PATHINFO_FILENAME),
            Event::findOrFail($eventId),
        );
    }

    private function fillFile(string $source, string $base, Event $event): JsonResponse
    {
        $target = tempnam(sys_get_temp_dir(), 'pptx');

        try {
            $report = $this->filler->fill(
                $source,
                $target,
                $this->data->values($event),
                $this->data->listValues($event),
                $this->data->imageValues($event),
                $this->data->conditionValues($event),
            );
            $content = (string) file_get_contents($target);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } finally {
            @unlink($target);
        }

        return response()->json([
            'filename' => FlowFilename::make($base.'_'.$event->name, 'pptx', $event->date),
            'file' => base64_encode($content),
            'replaced' => $report['replaced'],
            'unknown' => $report['unknown'],
        ]);
    }

    private function uploadError(mixed $file): ?JsonResponse
    {
        if (! $file || ! $file->isValid()) {
            return response()->json([
                'error' => 'Keine Datei angekommen. Ist sie größer als '.ini_get('upload_max_filesize').'B?',
            ], 422);
        }
        if (strtolower($file->getClientOriginalExtension()) !== 'pptx') {
            return response()->json(['error' => 'Bitte eine PowerPoint-Datei (.pptx) hochladen.'], 422);
        }

        return null;
    }

    /** @return list<array{name: string, size: int, modified: string}> */
    private function templateList(): array
    {
        $disk = $this->disk();
        $list = [];
        foreach ($disk->files(self::TEMPLATE_DIR) as $path) {
            if (! str_ends_with(strtolower($path), '.pptx')) {
                continue;
            }
            $list[] = [
                'name' => basename($path),
                'size' => $disk->size($path),
                'modified' => date(DATE_ATOM, $disk->lastModified($path)),
            ];
        }
        usort($list, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $list;
    }

    /** The stored path of an existing template, or null for unknown or unsafe names. */
    private function templatePath(string $name): ?string
    {
        if ($name !== basename($name) || ! str_ends_with(strtolower($name), '.pptx')) {
            return null;
        }
        $path = self::TEMPLATE_DIR.'/'.$name;

        return $this->disk()->exists($path) ? $path : null;
    }

    private function cleanName(string $original): string
    {
        $base = pathinfo(basename($original), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('#[\\\\/:*?"<>|\x00-\x1F]+#u', ' ', $base));

        return ($base === '' ? 'Vorlage' : $base).'.pptx';
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem|\Illuminate\Filesystem\FilesystemAdapter
    {
        return Storage::disk('local');
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->isFlowAdmin()) {
            return response()->json(['error' => 'Forbidden - admin role required'], 403);
        }

        return null;
    }
}
