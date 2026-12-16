<?php

namespace App\Filament\Resources\Huespeds\Schemas;

use App\Models\Huesped;
use App\Models\User;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class HuespedForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nombres')
                    ->label('Nombres')
                    ->required()
                    ->minLength(2)
                    ->maxLength(60)
                    ->rules(['regex:/^\s*[\pL\pM]+(?:\s+[\pL\pM]+)*\s*$/u'])
                    ->validationMessages([
                        'regex' => 'El nombre solo puede contener letras y espacios.',
                    ]),

                TextInput::make('apellido_paterno')
                    ->label('Apellido paterno')
                    ->required()
                    ->minLength(2)
                    ->maxLength(60)
                    ->rules(['regex:/^\s*[\pL\pM]+(?:\s+[\pL\pM]+)*\s*$/u'])
                    ->validationMessages([
                        'regex' => 'El apellido solo puede contener letras y espacios.',
                    ]),

                TextInput::make('apellido_materno')
                    ->label('Apellido materno')
                    ->nullable()
                    ->minLength(2)
                    ->maxLength(60)
                    ->rules(['regex:/^\s*[\pL\pM]+(?:\s+[\pL\pM]+)*\s*$/u'])
                    ->validationMessages([
                        'regex' => 'El apellido solo puede contener letras y espacios.',
                    ]),

                Select::make('tipo_documento')
                    ->label('Tipo de documento')
                    ->options([
                        'CI' => 'Cédula de identidad',
                        'PASAPORTE' => 'Pasaporte',
                        'DNI' => 'DNI',
                        'OTRO' => 'Otro',
                    ])
                    ->required()
                    ->native(false),

                TextInput::make('numero_documento')
                    ->label('Número de documento')
                    ->required()
                    ->maxLength(50)
                    ->unique(ignoreRecord: true)
                    ->rules(fn ($get): array => [
                        function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            $documento = trim((string) $value);
                            if (! preg_match('/^(?=.*[1-9A-Za-z])[A-Za-z0-9]+(?:[- ][A-Za-z0-9]+)*$/D', $documento)) {
                                $fail('Ingrese un documento válido; no puede contener solo ceros.');
                                return;
                            }
                            if ($get('tipo_documento') === 'CI' && $get('nacionalidad') === 'Bolivia'
                                && ! preg_match('/^[0-9]{5,12}(?:-[0-9A-Za-z]{1,3})?$/D', $documento)) {
                                $fail('Ingrese un número de CI boliviano válido (5 a 12 dígitos, con complemento opcional).');
                            }
                        },
                    ])
                    ->dehydrateStateUsing(fn (?string $state): ?string => $state === null ? null : trim($state)),

                TextInput::make('telefono')
                    ->label('Teléfono')
                    ->tel()
                    ->nullable()
                    ->maxLength(15)
                    ->rules(['regex:/^\+?(?=[0-9]*[1-9])[0-9]{7,15}$/D'])
                    ->validationMessages([
                        'regex' => 'Ingrese entre 7 y 15 dígitos, no todos ceros, con + inicial opcional.',
                        'max' => 'El teléfono no debe superar los 15 dígitos y el signo + opcional.',
                    ]),

                TextInput::make('correo_electronico')
                    ->label('Correo electrónico')
                    ->email()
                    ->required(fn (?Huesped $record): bool => (bool) $record?->user_id)
                    ->nullable()
                    ->dehydrateStateUsing(fn (?string $state): ?string => self::normalizarCorreo($state))
                    ->rules(fn (?Huesped $record): array => [
                        function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $correo = self::normalizarCorreo(is_string($value) ? $value : null);

                            if (! $correo) {
                                if ($record?->user_id) {
                                    $fail('El correo electrónico es obligatorio para un huésped con cuenta de acceso.');
                                }

                                return;
                            }

                            if (! preg_match('/^[^@\s]+@[^@\s.]+(?:\.[^@\s.]+)+$/D', $correo)) {
                                $fail('Ingrese un correo electrónico completo, con dominio válido.');
                                return;
                            }

                            $existeHuesped = Huesped::withTrashed()
                                ->whereRaw('LOWER(correo_electronico) = ?', [$correo])
                                ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                                ->exists();

                            if ($existeHuesped) {
                                $fail('El correo electrónico ya está registrado en otro huésped.');

                                return;
                            }

                            $existeUsuario = User::withTrashed()
                                ->whereRaw('LOWER(email) = ?', [$correo])
                                ->when($record?->user_id, fn ($query) => $query->whereKeyNot($record->user_id))
                                ->exists();

                            if ($existeUsuario) {
                                $fail('El correo electrónico ya pertenece a un usuario del sistema.');
                            }
                        },
                    ])
                    ->maxLength(255),

                Select::make('nacionalidad')
                    ->label('Nacionalidad')
                    ->options([
                        'Bolivia' => 'Bolivia',
                        'Argentina' => 'Argentina',
                        'Brasil' => 'Brasil',
                        'Chile' => 'Chile',
                        'Colombia' => 'Colombia',
                        'Ecuador' => 'Ecuador',
                        'Paraguay' => 'Paraguay',
                        'Perú' => 'Perú',
                        'Uruguay' => 'Uruguay',
                        'Venezuela' => 'Venezuela',
                        'México' => 'México',
                        'Estados Unidos' => 'Estados Unidos',
                        'España' => 'España',
                        'Otra' => 'Otra',
                    ])
                    ->required()
                    ->native(false)
                    ->live(),

                TextInput::make('nacionalidad_otra')
                    ->label('Especificar nacionalidad')
                    ->required(fn ($get) => $get('nacionalidad') === 'Otra')
                    ->visible(fn ($get) => $get('nacionalidad') === 'Otra')
                    ->maxLength(100),

                DatePicker::make('fecha_nacimiento')
                    ->label('Fecha de nacimiento')
                    ->required()
                    ->displayFormat('d/m/Y')
                    ->helperText('Edad mínima: 21 años cumplidos.')
                    ->maxDate(now('America/La_Paz')->subYears(21)->toDateString()),

                Toggle::make('estado')
                    ->label('Activo')
                    ->default(true)
                    ->required(),
            ]);
    }

    private static function normalizarCorreo(?string $correo): ?string
    {
        $correo = trim((string) $correo);

        return $correo === '' ? null : mb_strtolower($correo);
    }
}
