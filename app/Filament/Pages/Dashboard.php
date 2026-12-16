<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\DashboardAreaStats;
use App\Filament\Widgets\HabitacionesEstadoChart;
use App\Filament\Widgets\IngredientesCriticosWidget;
use App\Filament\Widgets\IngresosMensualesChart;
use App\Filament\Widgets\MetodosPagoChart;
use App\Filament\Widgets\PaquetesEstadoChart;
use App\Filament\Widgets\ReservacionesEstadoChart;
use App\Filament\Widgets\ReservacionesMensualesChart;
use App\Filament\Widgets\ToursEstadoChart;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class Dashboard extends BaseDashboard
{
    protected static bool $isDiscovered = false;

    protected static ?string $title = 'Métricas';

    protected static ?string $navigationLabel = 'Métricas';

    public function getColumns(): int | array
    {
        return ['default' => 1, 'lg' => 2, 'xl' => 3];
    }

    public function content(Schema $schema): Schema
    {
        $configuracion = [
            'administracion' => ['Administración', 'heroicon-o-chart-bar', [
                IngresosMensualesChart::class, ReservacionesMensualesChart::class,
                ToursEstadoChart::class, PaquetesEstadoChart::class,
            ]],
            'recepcion' => ['Recepción', 'heroicon-o-home-modern', [
                HabitacionesEstadoChart::class, ReservacionesEstadoChart::class, MetodosPagoChart::class,
            ]],
            'cocina' => ['Chef / Gastronomía', 'heroicon-o-cake', [IngredientesCriticosWidget::class]],
            'seguridad' => ['Super Admin', 'heroicon-o-shield-check', []],
        ];

        $tabs = [];
        foreach (DashboardAreaStats::areasPermitidas() as $area) {
            [$label, $icono, $graficos] = $configuracion[$area];
            $tabs[] = Tab::make($label)
                ->icon($icono)
                ->schema([
                    $this->gridArea($area, $graficos),
                ]);
        }

        $componentes = [$this->gridArea('general')];

        if ($tabs) {
            $componentes[] = Tabs::make('Áreas de gestión')
                ->tabs($tabs)
                ->columnSpanFull();
        }

        return $schema->components($componentes);
    }

    private function gridArea(string $area, array $graficos = []): Grid
    {
        $widgets = [
            DashboardAreaStats::make(['area' => $area]),
            ...$graficos,
        ];
        $componentes = $this->getWidgetsSchemaComponents($widgets);

        foreach ($componentes as $indice => $componente) {
            $componente->key('dashboard-' . $area . '-' . $indice);
        }

        return Grid::make($this->getColumns())
            ->schema($componentes)
            ->columnSpanFull();
    }

    public function getPageClasses(): array
    {
        return ['admin-metrics-dashboard'];
    }
}
