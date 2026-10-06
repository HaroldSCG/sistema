<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TeacherAssignmentResource\Pages;
use App\Models\TeacherAssignment;
use Filament\Forms;
use Filament\Schemas\Schema;
use App\Filament\Resources\BaseResource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\DeleteBulkAction;

class TeacherAssignmentResource extends BaseResource
{
    protected static ?string $model = TeacherAssignment::class;
    protected static string|\UnitEnum|null $navigationGroup = 'Gestión Académica';
    protected static ?string $navigationLabel = 'Asignaciones docentes';
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-link';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Forms\Components\Select::make('teacher_id')->relationship('teacher', 'first_name')->label('Docente')->searchable()->required(),
            Forms\Components\Select::make('course_id')->relationship('course', 'name')->label('Curso')->searchable()->required(),
            Forms\Components\Select::make('grade_id')->relationship('grade', 'name')->label('Grado'),
            Forms\Components\Select::make('section_id')->relationship('section', 'name')->label('Sección'),
            Forms\Components\Select::make('academic_period_id')->relationship('academicPeriod', 'name')->label('Período académico'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('teacher.first_name')->label('Docente'),
                Tables\Columns\TextColumn::make('course.name')->label('Curso'),
                Tables\Columns\TextColumn::make('grade.name')->label('Grado'),
                Tables\Columns\TextColumn::make('section.name')->label('Sección'),
                Tables\Columns\TextColumn::make('academicPeriod.name')->label('Período'),
            ])
            ->actions([EditAction::make()])
            ->bulkActions([DeleteBulkAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTeacherAssignments::route('/'),
            'create' => Pages\CreateTeacherAssignment::route('/create'),
            'edit' => Pages\EditTeacherAssignment::route('/{record}/edit'),
        ];
    }
}
