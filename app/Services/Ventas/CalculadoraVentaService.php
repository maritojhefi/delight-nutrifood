<?php

namespace App\Services\Ventas;

use App\Models\Venta;
use App\Helpers\CreateList;
use Illuminate\Support\Facades\DB;
use App\Services\Ventas\DTOs\VentaCalculosData;
use App\Services\Ventas\Contracts\CalculadoraVentaServiceInterface;
use App\Services\Ventas\Contracts\ConvenioServiceInterface;

class CalculadoraVentaService implements CalculadoraVentaServiceInterface
{
    public function __construct(
        private ConvenioServiceInterface $convenioService
    ) {}

    public function calcularVenta(Venta $venta, ?float $descuentoSaldo = 0): VentaCalculosData
    {
        $resultado = CreateList::crearlista($venta, $this->convenioService);

        $listaCuenta = $resultado[0];
        $subtotal = $resultado[1];
        $itemsCuenta = $resultado[2];
        $puntos = $resultado[3];
        $descuentoProductos = $resultado[4];
        $descuentoConvenio = $resultado[5] ?? 0;
        $totalAdicionales = $resultado[6] ?? 0;

        $subtotalConDescuento = $subtotal - $descuentoProductos - $descuentoConvenio - $descuentoSaldo - $venta->descuento + $totalAdicionales;

        return new VentaCalculosData(
            listaCuenta: $listaCuenta->toArray(),
            subtotal: $subtotal,
            itemsCuenta: $itemsCuenta,
            puntos: $puntos,
            descuentoProductos: $descuentoProductos,
            subtotalConDescuento: $subtotalConDescuento,
            descuentoSaldo: $descuentoSaldo,
            descuentoManual: $venta->descuento,
            descuentoConvenio: $descuentoConvenio,
            totalAdicionales: $totalAdicionales,
        );
    }

    public function calcularMaximoDescuentoSaldo(Venta $venta): float
    {
        if (!$venta->cliente) {
            return 0;
        }

        // users.saldo negativo = saldo a favor; positivo = deuda (no se puede usar como descuento)
        $saldoAFavor = round(-(float) $venta->cliente->saldo, 2);
        if ($saldoAFavor <= 0) {
            return 0;
        }

        $calculos = $this->calcularVenta($venta);
        return max(0, min($calculos->subtotalConDescuento, $saldoAFavor));
    }

    public function calcularSaldoResultante(float $totalAcumulado, float $subtotalConDescuento): array
    {
        // Redondeo a centavos: evita saldos residuales por imprecisión de floats
        $totalAcumulado = round($totalAcumulado, 2);
        $subtotalConDescuento = round($subtotalConDescuento, 2);

        if ($totalAcumulado === $subtotalConDescuento) {
            return [
                'saldoAFavorCliente' => null,
                'montoSaldo' => 0
            ];
        } elseif ($totalAcumulado < $subtotalConDescuento) {
            return [
                'saldoAFavorCliente' => false, // deuda del cliente
                'montoSaldo' => $subtotalConDescuento - $totalAcumulado
            ];
        } else {
            return [
                'saldoAFavorCliente' => true, // a favor del cliente
                'montoSaldo' => $totalAcumulado - $subtotalConDescuento
            ];
        }
    }

    public function actualizarTotalesVenta(Venta $venta): void
    {
        $calculos = $this->calcularVenta($venta);
        // dd($calculos);
        DB::table('ventas')
            ->where('id', $venta->id)
            ->update([
                'total' => $calculos->subtotal, // Total original sin descuentos
                'puntos' => $calculos->puntos
            ]);
    }
}
