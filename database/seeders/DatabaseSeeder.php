<?php

namespace Database\Seeders;

use App\Models\Cliente;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Primer hito: un único cliente (tu correo) con el filtro "menos de 70.000 € sin IVA".
     */
    public function run(): void
    {
        $email = config('licitaciones.alertas_email');
        if (! $email) {
            $this->command?->warn('Define ALERTAS_EMAIL en .env para crear el cliente de prueba.');

            return;
        }

        $cliente = Cliente::firstOrCreate(['email' => $email], ['nombre' => 'Cliente piloto']);
        $cliente->filtros()->firstOrCreate(['nombre' => 'Menos de 70.000 € sin IVA'], [
            'importe_max_sin_iva' => '70000.00',
        ]);
    }
}
