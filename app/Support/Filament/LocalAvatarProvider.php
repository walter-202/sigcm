<?php

declare(strict_types=1);

namespace App\Support\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/** El panel puede funcionar sin enviar iniciales a un servicio externo. */
final class LocalAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $name = Filament::getNameForDefaultAvatar($record);
        preg_match_all('/(?:^|\s)([\p{L}\p{N}])/u', trim($name), $matches);
        $initials = mb_strtoupper(implode('', array_slice($matches[1], 0, 2))) ?: '?';
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40">'
            .'<circle cx="20" cy="20" r="20" fill="#115e59"/>'
            .'<text x="20" y="26" text-anchor="middle" font-family="sans-serif" font-size="16" font-weight="600" fill="white">'
            .e($initials).'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
