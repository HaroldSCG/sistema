<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\Permiso;
use App\Filament\Resources\UserResource;
use App\Services\PermisosRolService;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /** @var array<string, list<string>> nombre del rol => valores de Permiso */
    public ?array $permisos = [];

    public function mount(): void
    {
        parent::mount();

        if (UserResource::puedeEditarPermisos()) {
            $this->permisosForm->fill(app(PermisosRolService::class)->actuales());
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }

    public function content(Schema $schema): Schema
    {
        $contenido = parent::content($schema);

        return $contenido->components([
            EmbeddedSchema::make('permisosForm')
                ->visible(fn () => UserResource::puedeEditarPermisos()),
            ...$contenido->getComponents(withHidden: true),
        ]);
    }

    /**
     * Permisos por rol (Superadmin y Administrador): lo que cada rol tiene de
     * base va marcado y bloqueado; lo demás se puede sumar o quitar.
     */
    public function permisosForm(Schema $schema): Schema
    {
        $listas = [];
        foreach (Permiso::rolesConfigurables() as $rol) {
            $opciones = [];
            foreach (Permiso::cases() as $permiso) {
                $opciones[$permiso->value] = $permiso->etiqueta().($permiso->esBase($rol) ? ' (de base)' : '');
            }

            $listas[] = CheckboxList::make($rol->value)
                ->label($rol->value)
                ->options($opciones)
                ->disableOptionWhen(fn (string $value) => Permiso::from($value)->esBase($rol))
                ->helperText('Los que dicen «de base» son del rol desde siempre: no se pueden quitar.');
        }

        return $schema
            ->statePath('permisos')
            ->components([
                Section::make('Permisos por rol')
                    ->description('Sume permisos a los roles. Superadmin y Administrador ya tienen todos; Lector QR solo escanea. Los cambios valen desde la siguiente página que abra cada usuario.')
                    ->icon('heroicon-o-key')
                    ->collapsible()
                    ->collapsed()
                    ->persistCollapsed()
                    ->id('permisos-por-rol')
                    ->columns(count($listas))
                    ->components($listas)
                    ->footer([
                        Action::make('guardarPermisos')
                            ->label('Guardar permisos')
                            ->icon('heroicon-o-check')
                            ->authorize(fn () => UserResource::puedeEditarPermisos())
                            ->action(fn () => $this->guardarPermisos()),
                    ]),
            ]);
    }

    public function guardarPermisos(): void
    {
        abort_unless(UserResource::puedeEditarPermisos(), 403);

        $servicio = app(PermisosRolService::class);
        // Sin getState(): la validación de CheckboxList rechaza las opciones
        // bloqueadas (las de base). El servicio descarta lo que no sea un
        // permiso válido o sea de base.
        $servicio->guardar((array) $this->permisos);
        $this->permisosForm->fill($servicio->actuales());

        Notification::make()->title('Permisos guardados')->success()->send();
    }
}
