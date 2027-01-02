<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TeamPlacesService;
use Illuminate\Http\JsonResponse;

/** Admin: the towns of the teams of this season on the map. */
class TeamPlacesController extends Controller
{
    public function __construct(private readonly TeamPlacesService $places) {}

    public function show(): JsonResponse
    {
        return response()->json($this->places->summary());
    }

    public function search(): JsonResponse
    {
        $this->places->search();

        return $this->show();
    }
}
