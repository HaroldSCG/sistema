<?php

namespace App\Filament\Resources;

use App\Enums\Rol;
use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Services\UsuarioDocenteService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;

/**
 * Administración > Usuarios y roles (solo Superadmin, ver UserPolicy).
 * Toda escritura pasa por UsuarioDocenteService.
 */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static ?string $navigationLabel = 'Usuarios y roles';

    protected static ?string $modelLabel = 'usuario';

    protected static ?string $pluralModelLabel = 'usuarios';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cuenta')
                ->columns(2)
                ->components([
                    TextInput::make('name')
                        ->label('Nombre')
                        ->maxLength(255)
                        ->required(fn (Get $get) => ! $get('es_docente'))
                        ->hidden(fn (Get $get) => (bool) $get('es_docente'))
                        ->helperText('Para un docente se arma con su nombre y apellido.'),
                    TextInput::make('email')
                        ->label('Correo')
                        ->email()
                        ->required()
                        ->maxLength(254)
                        ->unique(table: 'users', column: 'email', ignoreRecord: true),
                    TextInput::make('password')
                        ->label('Contraseña')
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->dehydrated(fn (?string $state) => filled($state))
                        ->required(fn (string $operation) => $operation === 'create')
                        ->helperText(fn (string $operation) => $operation === 'edit' ? 'Déjela vacía para no cambiarla.' : null),
                    Select::make('roles')
                        ->label('Roles')
                        ->multiple()
                        ->options(Rol::opciones())
                        ->helperText('Un usuario puede tener varios roles o ninguno. Lector QR va solo.')
                        ->rules([
                            fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get) {
                                $roles = (array) $value;
                                if (in_array(Rol::LectorQr->value, $roles, true) && (count($roles) > 1 || $get('es_docente'))) {
                                    $fail('Lector QR es una cuenta técnica: no se combina con otros roles ni con la condición de docente.');
                                }
                            },
                        ])
                        ->disableOptionWhen(fn (string $value, ?User $record) => $value === Rol::Superadmin->value && $record?->esSuperadmin()),
                ]),

            Section::make('Docente guía')
                ->components([
                    Checkbox::make('es_docente')
                        ->label('Es docente guía')
                        ->live(),
                    Callout::make('Al guardar se cerrarán sus asignaciones')
                        ->warning()
                        ->description(fn (?User $record) => static::describirAsignacionesAfectadas($record))
                        ->visible(fn (Get $get, ?User $record) => ! $get('es_docente') && $record?->esDocenteActivo()),
                    Section::make()
                        ->columns(2)
                        ->visible(fn (Get $get) => (bool) $get('es_docente'))
                        ->components([
                            TextInput::make('docente.Nombre')
                                ->label('Nombre')
                                ->required()
                                ->maxLength(50),
                            TextInput::make('docente.Apellido')
                                ->label('Apellido')
                                ->required()
                                ->maxLength(50),
                            TextInput::make('docente.Codigo_docente')
                                ->label('Código docente')
                                ->required()
                                ->maxLength(20)
                                // El registro del formulario es el usuario, no el docente: Filament
                                // excluiría users.id en la tabla Docente_guia. Se excluye el docente
                                // de este usuario por su propia llave.
                                ->unique(
                                    table: 'Docente_guia',
                                    column: 'Codigo_docente',
                                    ignoreRecord: false,
                                    modifyRuleUsing: fn (Unique $rule, ?User $record) => ($idDocente = $record?->docente?->ID_docente)
                                        ? $rule->ignore($idDocente, 'ID_docente')
                                        : $rule,
                                )
                                ->validationMessages(['unique' => 'Ese código ya lo tiene otro docente.']),
                            TextInput::make('docente.Telefono')
                                ->label('Teléfono')
                                ->tel()
                                ->maxLength(15),
                            DatePicker::make('docente.Fecha_ingreso')
                                ->label('Fecha de ingreso'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['roles', 'docente']))
            ->columns([
                TextColumn::make('name')->label('Nombre')->searchable()->sortable(),
                TextColumn::make('email')->label('Correo')->searchable(),
                TextColumn::make('roles.name')->label('Roles')->badge(),
                TextColumn::make('docente.Estado')
                    ->label('Docente guía')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 1 ? 'Activo' : 'Inactivo')
                    ->color(fn ($state) => $state === 1 ? 'success' : 'gray')
                    ->placeholder('No'),
                IconColumn::make('acceso')
                    ->label('Acceso')
                    ->state(fn (User $record) => $record->roles->isNotEmpty() || $record->esDocenteActivo())
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('quitarAcceso')
                    ->label('Quitar acceso')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (User $record) => 'Se le quitan los roles'
                        .($record->esDocenteActivo() ? ' y la condición de docente guía. '.static::describirAsignacionesAfectadas($record) : '.'))
                    ->hidden(fn (User $record) => $record->esSuperadmin() || ! ($record->roles->isNotEmpty() || $record->esDocenteActivo()))
                    ->action(function (User $record) {
                        app(UsuarioDocenteService::class)->quitarAcceso($record);
                        Notification::make()->title('Acceso retirado')->success()->send();
                    }),
                DeleteAction::make()
                    ->using(function (User $record) {
                        try {
                            app(UsuarioDocenteService::class)->eliminar($record);
                        } catch (ValidationException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return false;
                        }

                        return true;
                    }),
            ]);
    }

    public static function describirAsignacionesAfectadas(?User $record): string
    {
        if (! $record) {
            return '';
        }

        $asignaciones = app(UsuarioDocenteService::class)->asignacionesAfectadas($record);

        if ($asignaciones->isEmpty()) {
            return 'No tiene asignaciones vigentes ni programadas. Sus roles no cambian.';
        }

        $lista = $asignaciones
            ->map(fn ($a) => "{$a->Seccion} ({$a->Estado_actual}: ".($a->Estado_actual === 'Activa' ? 'termina ayer' : 'se cancela').')')
            ->implode('; ');

        return "Asignaciones afectadas: {$lista}. Sus roles no cambian.";
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}
