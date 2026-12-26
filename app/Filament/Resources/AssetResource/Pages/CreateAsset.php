<?php

namespace App\Filament\Resources\AssetResource\Pages;

use App\Filament\Resources\AssetResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAsset extends CreateRecord
{
    protected static string $resource = AssetResource::class;

    public function mount(): void
    {
        parent::mount();

        $name = request()->query('name');

        if (is_string($name) && trim($name) !== '') {
            $name = trim($name);

            $this->form->fill([
                'name' => $name,
                'hostname' => $name,
            ]);
        }
    }
}
