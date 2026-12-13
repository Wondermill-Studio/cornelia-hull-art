<?php

namespace App\Photos;

use App\Enums\SizesState;
use App\Models\Contracts\HasPhotographs;
use App\Models\Photograph;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A photograph as the studio's photo field receives it (work package 7
 * builds the field on this). Addresses are the studio's private routes;
 * nothing here is a public address.
 */
final class PhotoPresenter
{
    /**
     * @return array<string, mixed>
     */
    public static function present(Model&HasPhotographs $owner, Photograph $photo): array
    {
        $routes = self::routeNames($owner);
        $parameters = [$routes['parameter'] => $owner->getKey(), 'photo' => $photo->id];
        $sizes = [];

        // Ready, or regenerating: the sizes it has serve until new ones replace them.
        if ($photo->hasSizes()) {
            foreach ((array) $photo->sizes as $name => $size) {
                $sizes[$name] = [
                    'width' => $size['width'],
                    'height' => $size['height'],
                    'url' => route($routes['prefix'].'.size', [...$parameters, ...$photo->sizeRouteParameters($name)]),
                ];
            }
        }

        return [
            'id' => $photo->id,
            'standing' => $photo->standing(),
            'position' => $photo->position,
            'label' => $photo->label,
            'caption' => $photo->caption,
            'face' => $photo->face?->value,
            'alt_text' => $photo->alt_text,
            'width' => $photo->width,
            'height' => $photo->height,
            'original_name' => $photo->original_name,
            'byte_size' => $photo->byte_size,
            'checksum_sha256' => $photo->checksum_sha256,
            'sizes_state' => $photo->sizes_state->value,
            'sizes_message' => match (true) {
                $photo->sizes_state === SizesState::Failed => (string) __('photos.failed.'.($photo->sizes_error ?? 'other')),
                $photo->sizes_error !== null && $photo->hasSizes() => (string) __('photos.kept.'.$photo->sizes_error),
                default => null,
            },
            'sizes' => $sizes,
            'replaced_by_id' => $photo->replaced_by_id,
            'upload_id' => $photo->upload_id,
            'source_url' => route($routes['prefix'].'.source', $parameters),
            'status_url' => route($routes['prefix'].'.show', $parameters),
            'added_at' => $photo->created_at?->toIso8601String(),
            'removed_at' => $photo->deleted_at?->toIso8601String(),
        ];
    }

    /**
     * Every photograph of the piece, in order, and the removed ones, most
     * recently removed first; with the version the editor must send back.
     *
     * @return array<string, mixed>
     */
    public static function all(Model&HasPhotographs $owner): array
    {
        $column = Photograph::ownerColumn($owner);

        return [
            'lock_version' => (int) $owner->getAttribute('lock_version'),
            'photos' => Photograph::query()->where($column, $owner->getKey())->inOrder()->get()
                ->map(fn (Photograph $photo) => self::present($owner, $photo))->values()->all(),
            'removed' => Photograph::onlyTrashed()->where($column, $owner->getKey())->latest('deleted_at')->latest('id')->get()
                ->map(fn (Photograph $photo) => self::present($owner, $photo))->values()->all(),
        ];
    }

    /**
     * @return array{prefix: string, parameter: string}
     */
    public static function routeNames(Model&HasPhotographs $owner): array
    {
        return match ($owner->photoOwnerKind()) {
            'artwork' => ['prefix' => 'studio.artwork.photos', 'parameter' => 'artwork'],
            'page' => ['prefix' => 'studio.pages.photos', 'parameter' => 'page'],
            'series' => ['prefix' => 'studio.series.photos', 'parameter' => 'series'],
            default => throw new LogicException('There are no photo routes for a '.$owner->photoOwnerKind().' yet.'),
        };
    }
}
