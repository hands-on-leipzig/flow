<?php

namespace App\Http\Controllers\Api;

use App\Helpers\FlowFilename;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Pptx\PptxEventData;
use App\Pptx\PptxTemplateFiller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * PowerPoint probe (FLOW-1627): an admin uploads a template and gets it back filled
 * for the event. Nothing is stored.
 */
class PowerPointController extends Controller
{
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
        if (! $file || ! $file->isValid()) {
            return response()->json([
                'error' => 'Keine Datei angekommen. Ist sie größer als '.ini_get('upload_max_filesize').'B?',
            ], 422);
        }
        if (strtolower($file->getClientOriginalExtension()) !== 'pptx') {
            return response()->json(['error' => 'Bitte eine PowerPoint-Datei (.pptx) hochladen.'], 422);
        }

        $event = Event::findOrFail($eventId);
        $target = tempnam(sys_get_temp_dir(), 'pptx');

        try {
            $report = $this->filler->fill(
                $file->getRealPath(),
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

        $base = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);

        return response()->json([
            'filename' => FlowFilename::make($base.'_'.$event->name, 'pptx', $event->date),
            'file' => base64_encode($content),
            'replaced' => $report['replaced'],
            'unknown' => $report['unknown'],
        ]);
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
