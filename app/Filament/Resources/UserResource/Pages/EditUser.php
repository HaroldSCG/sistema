<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use App\Services\UsuarioDocenteService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var User $usuario */
        $usuario = $this->getRecord();
        $docente = $usuario->docente;

        $data['roles'] = $usuario->roles->pluck('name')->all();
        $data['es_docente'] = $docente?->Estado === 1;

        // Si ya fue docente, sus datos quedan listos para reactivarlo.
        $data['docente'] = $docente ? [
            'Nombre' => $docente->Nombre,
            'Apellido' => $docente->Apellido,
            'Codigo_docente' => $docente->Codigo_docente,
            'Telefono' => $docente->Telefono,
            'Fecha_ingreso' => $docente->Fecha_ingreso?->toDateString(),
        ] : [];

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(UsuarioDocenteService::class)->actualizar($record, $data);
    }
}
