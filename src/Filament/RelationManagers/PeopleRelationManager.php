<?php

declare(strict_types=1);

namespace Modules\Contacts\Filament\RelationManagers;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Modules\Contacts\Filament\Actions\ContactActions;
use Modules\Contacts\Filament\Concerns\RefusesStaleDialogs;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Modules\Contacts\Infrastructure\PersonalData\ContactDetails;

/**
 * The «Personas de contacto» tab of an organization. A person never lives outside one.
 */
class PeopleRelationManager extends RelationManager
{
    use RefusesStaleDialogs;

    protected static string $relationship = 'people';

    /**
     * Whoever may not manage contacts reads the people, nothing else, whatever page hosts the tab.
     */
    public function isReadOnly(): bool
    {
        $user = auth()->user();

        return ! $user instanceof UserModel
            || ! app(AuthorizationServiceInterface::class)->can($user, 'contacts:contacts.manage')
            || parent::isReadOnly();
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('contacts::contacts.relation_managers.people.title');
    }

    protected static function getModelLabel(): string
    {
        return __('contacts::contacts.model.person.singular');
    }

    protected static function getPluralModelLabel(): string
    {
        return __('contacts::contacts.model.person.plural');
    }

    /**
     * The fields of a contact person, shared by the tab and by the repeater of the creation form, so both
     * validate the same way.
     *
     * @return list<Component>
     */
    public static function personFields(): array
    {
        return [
            TextInput::make('name')
                ->label(__('contacts::contacts.fields.name'))
                ->required()
                ->maxLength(255),

            TextInput::make('role')
                ->label(__('contacts::contacts.fields.role'))
                ->maxLength(255),

            TextInput::make('email')
                ->label(__('contacts::contacts.fields.email'))
                ->email()
                ->maxLength(255)
                ->live(onBlur: true)
                // Another address is not shared until somebody says so. The stored one gets its mark back
                ->afterStateUpdated(function (Set $set, ?string $state, ?string $old, ?Model $record): void {
                    if ($record instanceof PersonModel && ContactDetails::emailKey($state) === ContactDetails::emailKey($record->email)) {
                        if ($record->email_is_shared) {
                            $set('email_is_shared', true);
                        }
                    } elseif (filled($old) && ContactDetails::emailKey($state) !== ContactDetails::emailKey($old)) {
                        $set('email_is_shared', false);
                    }
                }),

            TextInput::make('phone')
                ->label(__('contacts::contacts.fields.phone'))
                ->tel()
                ->maxLength(40),

            Checkbox::make('email_is_shared')
                ->label(__('contacts::contacts.fields.email_is_shared'))
                ->helperText(__('contacts::contacts.hints.email_is_shared'))
                ->columnSpanFull(),

            Textarea::make('notes')
                ->label(__('contacts::contacts.fields.notes'))
                ->helperText(__('contacts::contacts.hints.person_notes'))
                ->rows(3)
                ->maxLength(2000)
                ->columnSpanFull(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components(self::personFields())
            ->columns(2);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('contacts::contacts.fields.name'))
                    ->wrap()
                    ->sortable(),

                TextColumn::make('role')
                    ->label(__('contacts::contacts.fields.role'))
                    ->placeholder('—')
                    ->visibleFrom('sm'),

                TextColumn::make('email')
                    ->label(__('contacts::contacts.fields.email'))
                    ->placeholder('—')
                    // At lg the fixed sidebar leaves no more room than at md
                    ->visibleFrom('xl'),

                TextColumn::make('phone')
                    ->label(__('contacts::contacts.fields.phone'))
                    ->placeholder('—')
                    ->visibleFrom('2xl'),
            ])
            ->defaultSort('name')
            ->emptyStateHeading(__('contacts::contacts.relation_managers.people.empty_state'))
            ->emptyStateDescription(__('contacts::contacts.relation_managers.people.empty_state_description'))
            ->headerActions([
                CreateAction::make()
                    ->label(__('contacts::contacts.relation_managers.people.create'))
                    ->modalHeading(__('contacts::contacts.relation_managers.people.create')),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    $this->editAction(),
                    ContactActions::deletePerson(),
                ]),
            ]);
    }
}
