<?php

namespace App\Services\Ventas;

use Carbon\Carbon;
use App\Models\Caja;
use App\Models\User;
use App\Models\Setting;
use App\Helpers\GlobalHelper;
use App\Models\Venta;
use App\Models\MetodoPago;
use App\Models\Historial_venta;
use App\Events\CocinaPedidoEvent;
use Illuminate\Support\Facades\DB;
use App\Events\ActualizarDatosCajaEvent;
use App\Services\Ventas\DTOs\VentaResponse;
use App\Services\Ventas\Exceptions\VentaException;
use App\Services\Ventas\Contracts\SaldoServiceInterface;
use App\Services\Ventas\Contracts\VentaServiceInterface;
use App\Services\Ventas\Contracts\CalculadoraVentaServiceInterface;

class VentaService implements VentaServiceInterface
{
    public function __construct(
        private CalculadoraVentaServiceInterface $calculadoraService,
        private SaldoServiceInterface $saldoService
    ) {}

    public function crearVenta(int $usuarioId, int $sucursalId, ?int $clienteId = null, ?int $mesaId = null, ?string $tipo = null, ?string $reservadoAt = null): VentaResponse
    {
        try {
            $venta = Venta::create([
                'usuario_id' => $usuarioId,
                'sucursale_id' => $sucursalId,
                'cliente_id' => $clienteId,
                'mesa_id' => $mesaId,
                'tipo_entrega' => $tipo,
                'reservado_at' => $reservadoAt,
            ]);

            return VentaResponse::success($venta, 'Nueva venta creada');
        } catch (\Exception $e) {
            return VentaResponse::error('Error al crear venta: ' . $e->getMessage());
        }
    }

    public function cobrarVenta(Venta $venta, array $metodosSeleccionados, float $totalAcumulado, float $subtotalConDescuento, float $descuentoSaldo = 0): VentaResponse
    {
        try {
            // Validaciones previas
            $validacion = $this->validarVentaCobrable($venta, $metodosSeleccionados, $totalAcumulado, $subtotalConDescuento);
            if (!$validacion->success) {
                return $validacion;
            }

            // El descuento manual puede haber quedado por encima del límite (p. ej. si se quitaron productos)
            $validacion = $this->validarDescuentoManual($venta);
            if (!$validacion->success) {
                return $validacion;
            }

            $cajaActiva = Caja::where('sucursale_id', $venta->sucursale->id)
                ->whereDate('created_at', Carbon::today())
                ->first();

            if (!$cajaActiva) {
                throw VentaException::cajaSinAbrir();
            }

            if ($cajaActiva->estado !== 'abierto') {
                throw VentaException::cajaCerrada();
            }

            DB::beginTransaction();

            try {
                // Bloquear la venta y re-validar: evita doble cobro por doble envío
                // (dos peticiones simultáneas pasarían la validación previa de "pagado").
                $venta = Venta::whereKey($venta->id)->lockForUpdate()->first();
                if (!$venta || $venta->pagado) {
                    throw new VentaException('Esta venta ya se encuentra pagada!', 'warning');
                }

                $descuentoSaldo = round($descuentoSaldo, 2);
                if ($descuentoSaldo < 0) {
                    throw new VentaException('El descuento de saldo no puede ser negativo', 'warning');
                }
                if ($descuentoSaldo > 0) {
                    $this->validarDescuentoSaldoCobro($venta, $descuentoSaldo, $totalAcumulado, $subtotalConDescuento);
                }

                // Calcular datos de la venta
                $calculos = $this->calculadoraService->calcularVenta($venta, $descuentoSaldo);

                // El saldo usado no puede superar el total de la venta
                if ($descuentoSaldo > 0 && round($calculos->subtotalConDescuento, 2) < 0) {
                    throw new VentaException('El saldo a favor usado supera el total de la venta', 'warning');
                }

                // Determinar saldo resultante
                $saldoResultante = $this->calculadoraService->calcularSaldoResultante($totalAcumulado, $subtotalConDescuento);


                // Crear historial de venta
                $historialVenta = Historial_venta::create([
                    'caja_id' => $cajaActiva->id,
                    'usuario_id' => auth()->user()->id,
                    'sucursale_id' => $venta->sucursale_id,
                    'cliente_id' => $venta->cliente_id,
                    'total' => $calculos->subtotal - $calculos->descuentoProductos,
                    'puntos' => $calculos->puntos,
                    'descuento' => $venta->descuento,
                    'tipo' => 'N/A',
                    'saldo' => 0,
                    // Campos v2
                    'subtotal' => $calculos->subtotal,
                    'total_pagado' => $totalAcumulado,
                    'total_a_pagar' => $subtotalConDescuento,
                    'descuento_productos' => $calculos->descuentoProductos,
                    'descuento_saldo' => $descuentoSaldo,
                    'descuento_manual' => $venta->descuento,
                    'total_descuento' => $calculos->descuentoProductos + $venta->descuento,
                    'descuento_convenio' => $calculos->descuentoConvenio,
                    'saldo_monto' => $saldoResultante['montoSaldo'],
                    'a_favor_cliente' => $saldoResultante['saldoAFavorCliente'],
                ]);
                // Actualizar caja
                DB::table('cajas')
                    ->where('id', $cajaActiva->id)
                    ->increment('acumulado', $totalAcumulado);
                event(new ActualizarDatosCajaEvent($cajaActiva->id, 'Se cobró una venta de ' . $totalAcumulado . ' Bs', 'success'));

                // Consumir el saldo a favor usado como descuento (resta del saldo del cliente)
                if ($descuentoSaldo > 0) {
                    $respuestaSaldo = $this->saldoService->crearSaldoConsumo(
                        $venta->cliente_id,
                        $historialVenta->id,
                        $cajaActiva->id,
                        $descuentoSaldo,
                        auth()->user()->id
                    );
                    if (!$respuestaSaldo->success) {
                        throw new \Exception($respuestaSaldo->message);
                    }
                }

                // Crear saldo si es necesario
                if ($saldoResultante['montoSaldo'] > 0) {
                    $respuestaSaldo = $this->saldoService->crearSaldoCobranza(
                        $venta->cliente_id,
                        $historialVenta->id,
                        $cajaActiva->id,
                        $saldoResultante['montoSaldo'],
                        $saldoResultante['saldoAFavorCliente'],
                        auth()->user()->id
                    );
                    if (!$respuestaSaldo->success) {
                        throw new \Exception($respuestaSaldo->message);
                    }
                }

                // Guardar métodos de pago
                foreach ($metodosSeleccionados as $codigo => $data) {
                    if ($data['activo'] == true && isset($data['valor']) && is_numeric($data['valor'])) {
                        $metodo = MetodoPago::where('codigo', $codigo)->first();
                        $historialVenta->metodosPagos()->attach($metodo->id, ['monto' => $data['valor']]);
                    }
                }

                // Copiar productos al historial
                $productos = $venta->productos;
                foreach ($productos as $producto) {
                    $prodLista = collect($calculos->listaCuenta)->firstWhere('id', $producto->id);

                    $historialVenta->productos()->attach($producto->id, [
                        'cantidad' => $producto->pivot->cantidad,
                        'adicionales' => $producto->pivot->adicionales,
                        'precio_subtotal' => $prodLista['subtotal'] ?? 0,
                        'precio_unitario' => $prodLista['precio'] ?? $producto->precio,
                        'descuento_producto' => $prodLista['descuento_producto'] ?? 0,
                        'descuento_convenio' => $prodLista['descuento_convenio'] ?? 0,
                    ]);
                }

                // Marcar venta como pagada
                $venta->historial_venta_id = $historialVenta->id;
                $venta->pagado = true;
                $venta->save();

                DB::commit();

                return VentaResponse::success(
                    $venta->fresh(),
                    'Esta venta ahora se encuentra pagada!'
                );
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (VentaException $e) {
            return VentaResponse::error($e->getMessage(), [], null);
        } catch (\Exception $e) {
            return VentaResponse::error('Error al cobrar venta: ' . $e->getMessage());
        }
    }

    /**
     * Valida el saldo a favor usado como descuento. Debe llamarse dentro de la transacción:
     * bloquea al cliente para que dos cobros simultáneos no usen el mismo saldo.
     */
    private function validarDescuentoSaldoCobro(Venta $venta, float $descuentoSaldo, float $totalAcumulado, float $subtotalConDescuento): void
    {
        if (!$venta->cliente_id) {
            throw new VentaException('La venta no tiene cliente para usar saldo a favor', 'warning');
        }

        $cliente = User::whereKey($venta->cliente_id)->lockForUpdate()->first();

        // users.saldo negativo = saldo a favor; positivo = deuda (no se puede usar como descuento)
        $saldoAFavor = $cliente ? round(-(float) $cliente->saldo, 2) : 0;
        if ($saldoAFavor <= 0) {
            throw new VentaException('El cliente no tiene saldo a favor disponible', 'warning');
        }
        if ($descuentoSaldo > $saldoAFavor) {
            throw new VentaException('El máximo de saldo a favor que puede usar es de ' . $saldoAFavor . ' Bs', 'warning');
        }

        // Igual que en el POS: al usar saldo a favor el pago debe ser exacto (un solo saldo por venta)
        if (round($totalAcumulado, 2) != round($subtotalConDescuento, 2)) {
            throw new VentaException('Al usar saldo a favor, los métodos de pago deben cubrir exactamente el total', 'warning');
        }
    }

    public function cerrarVenta(Venta $venta): VentaResponse
    {
        try {
            if ($venta->cocina && !$venta->despachado_cocina) {
                throw VentaException::pedidoSinDespachar();
            }

            if (!$venta->pagado) {
                return VentaResponse::warning('Primero marque como pagado esta venta');
            }

            $venta->productos()->detach();
            $venta->delete();

            return VentaResponse::success(null, 'Se finalizó esta venta');
        } catch (VentaException $e) {
            return VentaResponse::warning($e->getMessage());
        } catch (\Exception $e) {
            return VentaResponse::error('Error al cerrar venta: ' . $e->getMessage());
        }
    }

    public function eliminarVenta(Venta $venta): VentaResponse
    {
        try {
            $venta->delete();
            return VentaResponse::warning('Venta eliminada', null);
        } catch (\Exception $e) {
            return VentaResponse::error('Error al eliminar venta: ' . $e->getMessage());
        }
    }

    public function cambiarClienteVenta(Venta $venta, User $cliente): VentaResponse
    {
        try {
            $venta->cliente_id = $cliente->id;
            $venta->usuario_manual = null;
            $venta->save();

            // Actualizar totales y descuentos ya que el nuevo cliente puede tener convenios diferentes
            $this->calculadoraService->actualizarTotalesVenta($venta);
            $this->actualizarTodosLosCamposDescuentos($venta);

            return VentaResponse::success(
                $venta->fresh(),
                "Se asignó a esta venta el cliente: {$cliente->name}"
            );
        } catch (\Exception $e) {
            return VentaResponse::error('Error al cambiar cliente: ' . $e->getMessage());
        }
    }

    public function agregarUsuarioManual(Venta $venta, string $usuarioManual): VentaResponse
    {
        try {
            if (empty(trim($usuarioManual))) {
                return VentaResponse::warning('Formato Incorrecto');
            }

            $venta->usuario_manual = $usuarioManual;
            $venta->save();

            return VentaResponse::success($venta->fresh(), 'Hecho!');
        } catch (\Exception $e) {
            return VentaResponse::error('Error al agregar usuario manual: ' . $e->getMessage());
        }
    }

    /**
     * Límite del descuento manual (aplica a todos los roles, admin incluido).
     * La base es el total a pagar sin descuento manual ni descuento por saldo.
     */
    public function limiteDescuentoManual(Venta $venta): ?array
    {
        $valor = GlobalHelper::getValorAtributoSetting(Setting::DESCUENTO_MANUAL_MAXIMO);
        $porcentaje = is_numeric($valor) ? max(0, min(100, (float) $valor)) : 100;

        $calculos = $this->calculadoraService->calcularVenta($venta);
        $base = max(0, $calculos->subtotalConDescuento + (float) $venta->descuento);

        return [
            'porcentaje' => $porcentaje,
            'base' => round($base, 2),
            // Redondeo hacia abajo a 2 decimales para no permitir más del porcentaje
            'maximo' => floor($base * $porcentaje) / 100,
        ];
    }

    /**
     * Valida que el descuento manual (el indicado o el que ya tiene la venta) no supere el límite
     */
    public function validarDescuentoManual(Venta $venta, ?float $descuento = null): VentaResponse
    {
        $descuento = $descuento ?? (float) $venta->descuento;

        if ($descuento < 0) {
            return VentaResponse::error('El descuento manual no puede ser negativo');
        }

        $limite = $this->limiteDescuentoManual($venta);
        if ($limite && $descuento > $limite['maximo'] + 0.001) {
            return VentaResponse::error(
                'El descuento manual máximo permitido por el administrador es ' . number_format($limite['maximo'], 2, '.', '')
                    . ' Bs (' . (float) $limite['porcentaje'] . '% del total). Corrige el descuento manual.'
            );
        }

        return VentaResponse::success($venta);
    }

    public function editarDescuento(Venta $venta, float $descuento): VentaResponse
    {
        try {
            $validacion = $this->validarDescuentoManual($venta, $descuento);
            if (!$validacion->success) {
                return $validacion;
            }

            $venta->descuento = $descuento;
            $venta->save();

            // Actualizar totales primero
            $this->calculadoraService->actualizarTotalesVenta($venta);

            // Actualizar campos de descuentos para todos los productos de manera eficiente
            $this->actualizarTodosLosCamposDescuentos($venta);

            return VentaResponse::success($venta->fresh(), 'Descuento actualizado!');
        } catch (\Exception $e) {
            return VentaResponse::error('Error al editar descuento: ' . $e->getMessage());
        }
    }

    /**
     * Actualiza los campos de descuentos para TODOS los productos de la venta
     * Este método calcula una sola vez y actualiza todos los productos en batch
     * Más eficiente que calcular por cada producto individualmente
     */
    private function actualizarTodosLosCamposDescuentos(Venta $venta): void
    {
        // Calcular descuentos una sola vez para todos los productos
        $calculos = $this->calculadoraService->calcularVenta($venta);

        if (empty($calculos->listaCuenta)) {
            return;
        }

        foreach ($calculos->listaCuenta as $prodLista) {
            // Calcular total original (precio original * cantidad)
            $totalOriginal = $prodLista['precio_original'] * $prodLista['cantidad'];

            DB::table('producto_venta')
                ->where('venta_id', $venta->id)
                ->where('producto_id', $prodLista['id'])
                ->update([
                    'total' => $totalOriginal,
                    'descuento_producto' => $prodLista['descuento_producto'] ?? 0,
                    'descuento_convenio' => $prodLista['descuento_convenio'] ?? 0,
                    'total_adicionales' => $prodLista['total_adicionales'] ?? 0,
                ]);
        }
    }

    public function enviarACocina(Venta $venta): VentaResponse
    {
        try {
            $venta->cocina = true;
            $venta->cocina_at = Carbon::now();
            $venta->save();

            // event(new CocinaPedidoEvent('Se actualizó la lista'));

            return VentaResponse::success($venta->fresh(), 'Se envió a cocina!');
        } catch (\Exception $e) {
            return VentaResponse::error('Error al enviar a cocina: ' . $e->getMessage());
        }
    }

    public function validarVentaModificable(Venta $venta): VentaResponse
    {
        if ($venta->pagado) {
            return VentaResponse::warning('La venta ya ha sido pagada, no se puede modificar');
        }

        return VentaResponse::success(null, 'Venta modificable');
    }

    public function validarVentaCobrable(Venta $venta, array $metodosSeleccionados, float $totalAcumulado, float $subtotalConDescuento): VentaResponse
    {
        if ($venta->pagado) {
            return VentaResponse::warning('Esta venta ya se encuentra pagada!');
        }

        if (!$venta->cliente && $totalAcumulado != $subtotalConDescuento) {
            return VentaResponse::error('Los métodos de pago no equivalen al monto total de la venta');
        }

        return VentaResponse::success(null, 'Venta válida para cobrar');
    }
}
