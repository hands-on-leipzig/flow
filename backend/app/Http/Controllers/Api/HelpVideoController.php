<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HelpVideo;
use App\Services\SharepointService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Videos on the help start page. Everyone reads them, the write routes sit under api/admin. */
class HelpVideoController extends Controller
{
    private const FOLDER = 'help-videos';

    public function __construct(private readonly SharepointService $sharepoint) {}

    public function index(): JsonResponse
    {
        return response()->json(
            HelpVideo::query()->orderBy('sort_order')->orderBy('id')->get()->map->toApiPayload()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $video = new HelpVideo($this->validated($request));
        $video->sort_order = (int) HelpVideo::query()->max('sort_order') + 1;
        $this->fetchImage($video);
        $video->save();

        return response()->json($video->toApiPayload(), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $video = HelpVideo::query()->findOrFail($id);
        $video->fill($this->validated($request));
        // A new link means a new video: the old picture no longer fits.
        if ($video->isDirty('url')) {
            $this->deleteImage($video);
            $this->fetchImage($video);
        }
        $video->save();

        return response()->json($video->toApiPayload());
    }

    public function destroy(int $id): JsonResponse
    {
        $video = HelpVideo::query()->findOrFail($id);
        $this->deleteImage($video);
        $video->delete();

        return response()->json(['ok' => true]);
    }

    public function uploadImage(Request $request, int $id): JsonResponse
    {
        $video = HelpVideo::query()->findOrFail($id);
        $request->validate(['file' => 'required|image|max:2048']);
        $this->deleteImage($video);
        $video->image_path = $request->file('file')->store(self::FOLDER, 'public');
        $video->save();

        return response()->json($video->toApiPayload());
    }

    public function reorder(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => 'required|array', 'ids.*' => 'integer'])['ids'];
        DB::transaction(function () use ($ids) {
            foreach (array_values($ids) as $position => $id) {
                HelpVideo::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        return $this->index();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:100',
            'url' => 'required|url:https|max:2000',
        ]);
    }

    private function fetchImage(HelpVideo $video): void
    {
        $image = $this->sharepoint->fetchThumbnail($video->url);
        if ($image === null) {
            return;
        }
        $path = self::FOLDER.'/'.Str::random(40).'.jpg';
        Storage::disk('public')->put($path, $image);
        $video->image_path = $path;
    }

    private function deleteImage(HelpVideo $video): void
    {
        if ($video->image_path) {
            Storage::disk('public')->delete($video->image_path);
            $video->image_path = null;
        }
    }
}
