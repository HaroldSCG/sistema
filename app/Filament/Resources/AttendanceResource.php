<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AttendanceResource\Pages;
use App\Models\Attendance;
use Filament\Forms;
use Filament\Forms\Form;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AttendanceResource extends BaseResource
{
    protected static ?string $model = Attendance::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Asistencia';
    protected static ?string $navigationLabel = 'Control de asistencia';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-circle';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('student_id')->relationship('student', 'first_name')->label('Estudiante')->searchable()->required(),
            Forms\Components\DatePicker::make('date')->label('Fecha')->required(),
            Forms\Components\TimePicker::make('time')->label('Hora'),
            Forms\Components\Select::make('status')->label('Estado')->options([
                'Presente' => 'Presente',
                'Ausente' => 'Ausente',
                'Tarde' => 'Tarde',
                'Justificada' => 'Justificada',
            ])->required(),
            Forms\Components\Select::make('method')->label('Método')->options(['QR' => 'QR', 'Manual' => 'Manual'])->required(),
            Forms\Components\Textarea::make('observation')->label('Observación'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('student.first_name')->label('Estudiante')->searchable(),
                Tables\Columns\TextColumn::make('date')->date(),
                Tables\Columns\TextColumn::make('time')->time(),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('method')->badge(),
            ])
            ->filters([
                Tables\Filters\Filter::make('date')
                    ->form([
                        Forms\Components\DatePicker::make('date')->label('Fecha'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query->when(
                            $data['date'] ?? null,
                            fn (Builder $query, $date): Builder => $query->whereDate('date', $date),
                        );
                    }),
                Tables\Filters\SelectFilter::make('student')->relationship('student', 'first_name'),
                Tables\Filters\SelectFilter::make('grade')
                    ->label('Grado')
                    ->options(fn (): array => \App\Models\Grade::query()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $gradeId): Builder => $query->whereHas('student', fn (Builder $studentQuery) => $studentQuery->where('grade_id', $gradeId)),
                    )),
                Tables\Filters\SelectFilter::make('section')
                    ->label('Sección')
                    ->options(fn (): array => \App\Models\Section::query()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $sectionId): Builder => $query->whereHas('student', fn (Builder $studentQuery) => $studentQuery->where('section_id', $sectionId)),
                    )),
                Tables\Filters\SelectFilter::make('status')->options(['Presente' => 'Presente', 'Ausente' => 'Ausente', 'Tarde' => 'Tarde', 'Justificada' => 'Justificada']),
                Tables\Filters\SelectFilter::make('method')->options(['QR' => 'QR', 'Manual' => 'Manual']),
            ])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAttendances::route('/'),
            'create' => Pages\CreateAttendance::route('/create'),
            'edit' => Pages\EditAttendance::route('/{record}/edit'),
        ];
    }
}
