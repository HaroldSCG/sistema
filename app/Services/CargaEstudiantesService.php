<?php

namespace App\Services;

use App\Models\Estudiante;
use App\Support\Bitacora;
use App\Support\ErroresBd;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Carga de estudiantes desde Excel: la plantilla (código personal, nombre y
 * apellido en las columnas A, B y C), la lectura del archivo lleno, la
 * revisión de cada fila y la creación de una en una, para que un error no
 * detenga a las demás.
 */
class CargaEstudiantesService
{
    public const ENCABEZADOS = ['Código personal', 'Nombre', 'Apellido'];

    /** Filas que se leen como máximo de un archivo. */
    public const LIMITE = 1000;

    /** Estado de una fila sin problemas. */
    public const LISTA = 'Lista para crear';

    /** Largo máximo de cada columna en la tabla Estudiante. */
    private const LARGOS = ['codigo' => 20, 'nombre' => 50, 'apellido' => 50];

    /** Filas vacías con formato de texto, para que Excel no quite los ceros a la izquierda del código. */
    private const FILAS_PLANTILLA = 500;

    public function plantilla(): BinaryFileResponse
    {
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';

        $writer = new Writer;
        $writer->getOptions()->setColumnWidth(20, 1);
        $writer->getOptions()->setColumnWidth(30, 2, 3);
        $writer->openToFile($ruta);
        $writer->getCurrentSheet()->setName('Estudiantes');
        $writer->addRow(Row::fromValues(self::ENCABEZADOS, (new Style)->setFontBold()));

        $texto = (new Style)->setFormat('@');
        for ($i = 0; $i < self::FILAS_PLANTILLA; $i++) {
            $writer->addRow(new Row([Cell::fromValue(null, $texto), Cell::fromValue(null, $texto), Cell::fromValue(null, $texto)]));
        }

        $writer->close();

        return response()->download($ruta, 'plantilla-estudiantes.xlsx')->deleteFileAfterSend();
    }

    /**
     * Columnas A, B y C de la primera hoja; lo demás se ignora. Se salta la
     * fila de encabezados y las filas vacías.
     *
     * @return list<array{codigo: string, nombre: string, apellido: string}>
     *
     * @throws RuntimeException si no es un Excel legible o trae demasiadas filas
     */
    public function leer(string $ruta): array
    {
        $reader = new Reader;

        try {
            $reader->open($ruta);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo abrir el archivo. Use la plantilla en formato Excel (.xlsx).');
        }

        $filas = [];

        try {
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $row) {
                    $celdas = $row->getCells();
                    [$codigo, $nombre, $apellido] = array_map(
                        fn (int $i) => self::texto(isset($celdas[$i]) ? $celdas[$i]->getValue() : null),
                        [0, 1, 2],
                    );

                    if ($codigo === '' && $nombre === '' && $apellido === '') {
                        continue;
                    }

                    if ($filas === [] && self::esEncabezado($codigo)) {
                        continue;
                    }

                    if (count($filas) === self::LIMITE) {
                        throw new RuntimeException('El archivo tiene más de '.self::LIMITE.' estudiantes. Divídalo en varios archivos.');
                    }

                    $filas[] = ['codigo' => $codigo, 'nombre' => $nombre, 'apellido' => $apellido];
                }

                break; // solo la primera hoja
            }
        } finally {
            $reader->close();
        }

        return $filas;
    }

    /**
     * Problemas de cada fila antes de crearla: datos faltantes o largos, un
     * código repetido en la tabla o que ya tiene otro estudiante.
     *
     * @param  array<array-key, array{codigo?: ?string, nombre?: ?string, apellido?: ?string}>  $filas
     * @return array<array-key, string> el estado de cada fila: LISTA o el problema
     */
    public function revisar(array $filas): array
    {
        $codigos = array_map(fn (array $f) => mb_strtolower(trim((string) ($f['codigo'] ?? ''))), $filas);
        $repeticiones = array_count_values(array_filter($codigos, fn (string $c) => $c !== ''));

        $existentes = DB::table('Estudiante')
            ->whereIn('Codigo_personal', array_keys($repeticiones))
            ->get(['Codigo_personal', 'Nombre', 'Apellido'])
            ->mapWithKeys(fn ($e) => [mb_strtolower($e->Codigo_personal) => "{$e->Nombre} {$e->Apellido}"]);

        $estados = [];
        foreach ($filas as $clave => $fila) {
            $problemas = [];

            foreach (['codigo' => 'el código personal', 'nombre' => 'el nombre', 'apellido' => 'el apellido'] as $campo => $nombre) {
                $valor = trim((string) ($fila[$campo] ?? ''));
                if ($valor === '') {
                    $problemas[] = "Falta {$nombre}.";
                } elseif (mb_strlen($valor) > self::LARGOS[$campo]) {
                    $problemas[] = ucfirst($nombre).' tiene más de '.self::LARGOS[$campo].' caracteres.';
                }
            }

            $codigo = $codigos[$clave];
            if ($codigo !== '' && $repeticiones[$codigo] > 1) {
                $problemas[] = 'El código se repite en otra fila.';
            }
            if ($codigo !== '' && isset($existentes[$codigo])) {
                $problemas[] = "Ya existe un estudiante con este código ({$existentes[$codigo]}).";
            }

            $estados[$clave] = $problemas === [] ? self::LISTA : implode(' ', $problemas);
        }

        return $estados;
    }

    /**
     * Crea un estudiante activo.
     *
     * @param  array{codigo: string, nombre: string, apellido: string}  $fila
     * @return string|null null si se creó; si no, el motivo
     */
    public function crear(array $fila): ?string
    {
        try {
            Bitacora::conContexto(['Origen' => 'Carga desde Excel'], fn () => Estudiante::query()->create([
                'Codigo_personal' => trim($fila['codigo']),
                'Nombre' => trim($fila['nombre']),
                'Apellido' => trim($fila['apellido']),
            ]));

            return null;
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return 'Ya existe un estudiante con este código.';
            }

            if (ErroresBd::esDeNegocio($e)) {
                return ErroresBd::mensaje($e);
            }

            Log::error('Carga de estudiantes: '.$e->getMessage());

            return 'No se pudo crear por un error de la base de datos.';
        }
    }

    /** Valor de una celda como texto: los números sin decimales de más y las fechas como AAAA-MM-DD. */
    private static function texto(mixed $valor): string
    {
        return trim(match (true) {
            $valor === null => '',
            $valor instanceof DateTimeInterface => $valor->format('Y-m-d'),
            is_float($valor) && floor($valor) === $valor && abs($valor) < 1e15 => (string) (int) $valor,
            is_bool($valor) => $valor ? 'VERDADERO' : 'FALSO',
            default => (string) $valor,
        });
    }

    private static function esEncabezado(string $valor): bool
    {
        $valor = mb_strtolower($valor);

        return str_contains($valor, 'código') || str_contains($valor, 'codigo');
    }
}
