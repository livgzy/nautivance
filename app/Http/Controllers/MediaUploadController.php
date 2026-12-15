<?php

namespace App\Http\Controllers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class MediaUploadController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
 
        $validator = Validator::make($request->all(), [
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:2048'],
        ]);
 
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }
 
        $path = $request->file('image')->store('media', 'public');
 
        Log::info('admin.media.uploaded', ['admin_id' => $request->user()->id, 'path' => $path, 'ip' => $request->ip()]);
        

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk('public');
        return response()->json(['url' => $disk->url($path)]);
    }
}
