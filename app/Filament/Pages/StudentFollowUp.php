<?php

namespace App\Filament\Pages;

use App\Filament\Pages\BasePage;

class StudentFollowUp extends BasePage
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';
    protected static string|\UnitEnum|null $navigationGroup = 'Seguimiento';
    protected static ?string $navigationLabel = 'Seguimiento estudiantil';
    protected static ?string $title = 'Seguimiento estudiantil';
    protected string $view = 'filament.pages.student-follow-up';
}
