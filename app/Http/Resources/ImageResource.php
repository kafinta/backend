<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ImageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'path' => $this->path,
            'url' => $this->url ?? asset('storage/' . ltrim(str_replace('/storage/', '', $this->path), '/')),
            'alt_text' => $this->alt_text,
            'is_primary' => $this->is_primary ?? false,
        ];
    }
}
