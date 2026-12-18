<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\Permiso;
use App\Filament\Resources\UserResource;
use App\Services\PermisosRolService;
use Filament\Actions;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    /** @var array<string, list<string>> clave de Permiso::columnas() => valores de Permiso marcados */
    public ?array $permisos = [];

    public function mount(): void
    {
        parent::mount();

        if (UserResource::puedeEditarPermisos()) {
            $this->llenarPermisos();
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
     * Permisos por rol (Superadmin y Administrador): una cuadrícula con los
     * permisos en filas y los roles en columnas. Lo de base va marcado y
     * bloqueado; lo que no aplica a la columna lleva una raya.
     */
    public function permisosForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Permisos por rol')
                    ->description('Marque qué puede hacer cada rol. Los marcados con candado son de base y no se pueden quitar. Los cambios valen desde la siguiente página que abra cada usuario.')
                    ->icon('heroicon-o-key')
                    ->collapsible()
                    ->collapsed()
                    ->persistCollapsed()
                    ->id('permisos-por-rol')
                    ->components([
                        View::make('filament.usuarios.permisos-por-rol')
                            ->viewData([
                                'columnas' => Permiso::columnas(),
                                'permisosLista' => Permiso::cases(),
                            ]),
                    ])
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

        // De claves del formulario a nombres de columna; el servicio descarta
        // lo que no sea un permiso válido, sea de base o no aplique.
        $porColumna = [];
        foreach (Permiso::columnas() as $clave => $columna) {
            $porColumna[$columna] = array_values((array) ($this->permisos[$clave] ?? []));
        }

        app(PermisosRolService::class)->guardar($porColumna);
        $this->llenarPermisos();

        Notification::make()->title('Permisos guardados')->success()->send();
    }

    protected function llenarPermisos(): void
    {
        $actuales = app(PermisosRolService::class)->actuales();

        $this->permisos = [];
        foreach (Permiso::columnas() as $clave => $columna) {
            $this->permisos[$clave] = $actuales[$columna] ?? [];
        }
    }
}
