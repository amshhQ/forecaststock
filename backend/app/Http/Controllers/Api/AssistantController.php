<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Assistant\AssistantService;
use App\Services\Assistant\DataCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssistantController extends Controller
{
    public function chat(Request $request, AssistantService $assistant): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:300'],
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where('user_id', $request->user()->id)],
        ], [
            'product_id.exists' => 'Produk tidak ditemukan.',
        ]);

        return response()->json($assistant->answer($request->user(), $data['message'], $data['product_id'] ?? null));
    }

    public function checks(Request $request, DataCheckService $checks): JsonResponse
    {
        return response()->json($checks->run($request->user()));
    }
}
