<?php

namespace App\Filament\Widgets;

use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class DashboardAreaStats extends AdminDashboardStats
{
    #[Locked]
    public string $area = 'general';

    protected function getHeading(): ?string
    {
        return match ($this->area) {
            'general' => 'Resumen general',
            'administracion' => 'Indicadores administrativos',
            'recepcion' => 'Indicadores de recepción',
            'cocina' => 'Indicadores de gastronomía',
            'seguridad' => 'Indicadores de seguridad',
            default => 'Indicadores',
        };
    }

    protected function getDescription(): ?string
    {
        return $this->area === 'general'
            ? 'Indicadores clave de acuerdo con tu rol.'
            : null;
    }

    public static function areasPermitidas(): array
    {
        return match (Filament::auth()->user()?->role?->nombre) {
            'SUPER ADMIN' => ['administracion', 'recepcion', 'cocina', 'seguridad'],
            'ADMIN' => ['administracion', 'recepcion', 'cocina'],
            'RECEPCIONISTA' => ['recepcion'],
            'CHEF' => ['cocina'],
            default => [],
        };
    }

    protected function getStats(): array
    {
        $areas = static::areasPermitidas();

        if (! static::canView() || ! $areas || ($this->area !== 'general' && ! in_array($this->area, $areas, true))) {
            return [];
        }

        $stats = parent::getStats();

        if ($this->area === 'general') {
            $prioridades = match (Filament::auth()->user()?->role?->nombre) {
                'CHEF' => ['ingredientes bajo stock', 'platos disponibles', 'menus publicados hoy', 'ingredientes registrados'],
                'RECEPCIONISTA' => ['habitaciones disponibles', 'reservaciones activas', 'check-ins pendientes de hoy', 'check-outs pendientes de hoy'],
                default => ['habitaciones disponibles', 'reservaciones activas', 'ingresos del mes', 'ingredientes bajo stock'],
            };

            $ordenados = [];
            foreach ($prioridades as $prioridad) {
                foreach ($stats as $indice => $stat) {
                    if ($this->normalizarEtiqueta((string) $stat->getLabel()) === $prioridad) {
                        $ordenados[] = $stat;
                        unset($stats[$indice]);
                        break;
                    }
                }
            }

            return array_slice([...$ordenados, ...array_values($stats)], 0, 4);
        }

        return array_values(array_filter($stats, fn ($stat): bool => $this->clasificar($this->normalizarEtiqueta((string) $stat->getLabel())) === $this->area));
    }

    private function normalizarEtiqueta(string $label): string
    {
        return Str::lower(Str::ascii($label));
    }

    private function clasificar(string $label): string
    {
        return match (true) {
            str_contains($label, 'usuario'), str_contains($label, 'rol') => 'seguridad',
            str_contains($label, 'ingrediente'), str_contains($label, 'plato'), str_contains($label, 'menu'), str_contains($label, 'consumo') => 'cocina',
            str_contains($label, 'habitacion'), str_contains($label, 'reservacion'), str_contains($label, 'huesped'), str_contains($label, 'check-'), str_contains($label, 'pago pendiente') => 'recepcion',
            default => 'administracion',
        };
    }
}
