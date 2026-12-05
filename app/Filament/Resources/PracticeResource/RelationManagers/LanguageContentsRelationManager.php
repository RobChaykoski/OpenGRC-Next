<?php

namespace App\Filament\Resources\PracticeResource\RelationManagers;

use App\Models\LanguageContent;
use App\Models\LanguageLayer;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The four language layers of one practice.
 *
 * The form shows the fields for the selected layer. The content JSON is built
 * on save, so the same table serves business, operational, technical and
 * compliance without a column per audience.
 */
class LanguageContentsRelationManager extends RelationManager
{
    protected static string $relationship = 'languageContents';

    protected static ?string $title = 'Language layers';

    protected static ?string $recordTitleAttribute = 'title';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('language_layer_id')
                    ->label('Layer')
                    ->options(fn (): array => LanguageLayer::query()->orderBy('sort')->pluck('name', 'id')->all())
                    ->required()
                    ->live(),
                TextInput::make('locale')
                    ->default('en')
                    ->required()
                    ->maxLength(10),
                TextInput::make('title')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                Textarea::make('description')
                    ->columnSpanFull(),

                Textarea::make('risk')
                    ->label('Risk')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'business')
                    ->columnSpanFull(),
                Textarea::make('impact')
                    ->label('Impact')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'business')
                    ->columnSpanFull(),

                TagsInput::make('actions')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'operational')
                    ->columnSpanFull(),
                TagsInput::make('proof_examples')
                    ->label('Proof examples')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'operational')
                    ->columnSpanFull(),
                TextInput::make('estimated_effort')
                    ->label('Estimated effort')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'operational'),
                TextInput::make('estimated_time')
                    ->label('Estimated time')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'operational'),

                TagsInput::make('technologies')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'technical')
                    ->columnSpanFull(),
                TagsInput::make('configuration_requirements')
                    ->label('Configuration requirements')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'technical')
                    ->columnSpanFull(),

                TagsInput::make('controls')
                    ->label('Framework controls')
                    ->visible(fn (Get $get): bool => $this->layer($get) === 'compliance')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('layer.name')
                    ->label('Layer')
                    ->badge()
                    ->sortable(),
                TextColumn::make('title')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('locale')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->mutateDataUsing(fn (array $data): array => $this->mutate($data)),
            ])
            ->recordActions([
                EditAction::make()
                    ->fillForm(fn (LanguageContent $record): array => $this->formState($record))
                    ->mutateDataUsing(fn (array $data): array => $this->mutate($data)),
                DeleteAction::make(),
            ]);
    }

    private function layer(Get $get): ?string
    {
        $id = $get('language_layer_id');

        if (blank($id)) {
            return null;
        }

        return LanguageLayer::query()->find($id)?->key?->value;
    }

    /**
     * Move the layer-specific fields into the content JSON.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function mutate(array $data): array
    {
        $fields = [
            'risk',
            'impact',
            'actions',
            'proof_examples',
            'estimated_effort',
            'estimated_time',
            'technologies',
            'configuration_requirements',
            'controls',
        ];

        $content = [];

        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];
            unset($data[$field]);

            if (filled($value)) {
                $content[$field] = $value;
            }
        }

        $data['content'] = $content;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function formState(LanguageContent $record): array
    {
        $content = $record->content ?? [];

        return [
            'language_layer_id' => $record->language_layer_id,
            'locale' => $record->locale,
            'title' => $record->title,
            'description' => $record->description,
            'risk' => $content['risk'] ?? null,
            'impact' => $content['impact'] ?? null,
            'actions' => $content['actions'] ?? [],
            'proof_examples' => $content['proof_examples'] ?? [],
            'estimated_effort' => $content['estimated_effort'] ?? null,
            'estimated_time' => $content['estimated_time'] ?? null,
            'technologies' => $content['technologies'] ?? [],
            'configuration_requirements' => $content['configuration_requirements'] ?? [],
            'controls' => $content['controls'] ?? [],
        ];
    }
}
