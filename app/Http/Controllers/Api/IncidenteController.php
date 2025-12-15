<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incidente;
use App\Models\Envio;
use App\Services\AlmacenIntegrationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Auth;

class IncidenteController extends Controller
{
    /**
     * Reportar un incidente durante el trayecto
     * POST /api/envios/{envioId}/incidentes
     */
    public function reportar(Request $request, $envioId)
    {
        try {
            $request->validate([
                'tipo_incidente' => 'required|string|max:255',
                'descripcion' => 'required|string',
                'accion' => 'required|in:cancelar,continuar',
                'foto_base64' => 'nullable|string',
                'ubicacion_lat' => 'nullable|numeric',
                'ubicacion_lng' => 'nullable|numeric',
            ]);

            $envio = Envio::with(['asignacion.transportista', 'almacenDestino'])->findOrFail($envioId);

            // Verificar que el envío esté en tránsito
            if ($envio->estado !== 'en_transito') {
                return response()->json([
                    'success' => false,
                    'error' => 'Solo se pueden reportar incidentes cuando el envío está en tránsito'
                ], 400);
            }

            // Obtener transportista autenticado
            $transportista = Auth::user();
            if (!$transportista) {
                return response()->json([
                    'success' => false,
                    'error' => 'Usuario no autenticado'
                ], 401);
            }

            DB::beginTransaction();

            // Guardar foto si existe
            $fotoUrl = null;
            if ($request->foto_base64) {
                try {
                    $directorio = "incidentes/{$envioId}";
                    if (!\Storage::exists($directorio)) {
                        \Storage::makeDirectory($directorio);
                    }
                    
                    $nombreArchivo = 'incidente_' . time() . '.jpg';
                    $fotoContent = base64_decode($request->foto_base64);
                    
                    if ($fotoContent) {
                        $rutaCompleta = "{$directorio}/{$nombreArchivo}";
                        \Storage::put($rutaCompleta, $fotoContent);
                        $fotoUrl = $rutaCompleta;
                    }
                } catch (\Exception $e) {
                    Log::warning('Error guardando foto de incidente', [
                        'envio_id' => $envioId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Crear el incidente
            $incidente = Incidente::create([
                'envio_id' => $envioId,
                'transportista_id' => $transportista->id,
                'tipo_incidente' => $request->tipo_incidente,
                'descripcion' => $request->descripcion,
                'foto_url' => $fotoUrl,
                'accion' => $request->accion,
                'estado' => 'pendiente',
                'ubicacion_lat' => $request->ubicacion_lat,
                'ubicacion_lng' => $request->ubicacion_lng,
                'fecha_reporte' => now(),
            ]);

            // Si la acción es cancelar, marcar el envío como cancelado
            if ($request->accion === 'cancelar') {
                $envio->estado = 'cancelado';
                $envio->observaciones = ($envio->observaciones ?? '') . "\n\n[INCIDENTE] Cancelado por incidente: " . $request->descripcion;
                $envio->save();
            } else {
                // Si continúa, solo agregar nota en observaciones
                $envio->observaciones = ($envio->observaciones ?? '') . "\n\n[INCIDENTE] Incidente reportado pero envío continúa: " . $request->descripcion;
                $envio->save();
            }

            DB::commit();

            // Notificar al admin de plantaCruds (log por ahora, se puede mejorar con notificaciones)
            Log::warning('🚨 INCIDENTE REPORTADO', [
                'incidente_id' => $incidente->id,
                'envio_id' => $envioId,
                'envio_codigo' => $envio->codigo,
                'transportista' => $transportista->name,
                'tipo' => $request->tipo_incidente,
                'accion' => $request->accion,
                'descripcion' => $request->descripcion,
            ]);

            // Notificar al almacén destino
            $this->notificarAlmacen($incidente, $envio);

            return response()->json([
                'success' => true,
                'message' => $request->accion === 'cancelar' 
                    ? 'Incidente reportado y envío cancelado' 
                    : 'Incidente reportado, envío continúa',
                'data' => [
                    'incidente_id' => $incidente->id,
                    'envio_estado' => $envio->estado,
                ]
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'error' => 'Datos inválidos',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al reportar incidente', [
                'envio_id' => $envioId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Error al reportar incidente: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Notificar al almacén destino sobre el incidente
     */
    private function notificarAlmacen(Incidente $incidente, Envio $envio)
    {
        try {
            // Usar reflexión para acceder al método privado o crear una instancia del servicio
            $almacenService = new AlmacenIntegrationService();
            
            // Intentar obtener pedido_id desde las observaciones del envío
            $pedidoAlmacenId = null;
            $observaciones = $envio->observaciones ?? '';
            
            // Buscar patrones comunes en observaciones
            if (preg_match('/pedido[_\s]*almacen[_\s]*id[:\s]*(\d+)/i', $observaciones, $matches)) {
                $pedidoAlmacenId = (int) $matches[1];
            } elseif (preg_match('/pedido[_\s]*id[:\s]*(\d+)/i', $observaciones, $matches)) {
                $pedidoAlmacenId = (int) $matches[1];
            }
            
            // Si no se encuentra en observaciones, buscar por código de envío en la API
            if (!$pedidoAlmacenId && $envio->codigo) {
                try {
                    $apiUrl = config('services.almacen.api_url', env('ALMACEN_API_URL', 'http://localhost:8002/api'));
                    $response = Http::timeout(5)->get("{$apiUrl}/pedidos/buscar-por-envio", [
                        'envio_codigo' => $envio->codigo,
                        'envio_id' => $envio->id,
                    ]);
                    
                    if ($response->successful() && $response->json('success')) {
                        $pedidoAlmacenId = $response->json('data.id');
                    }
                } catch (\Exception $e) {
                    Log::debug("No se pudo buscar pedido por código de envío: " . $e->getMessage());
                }
            }

            if (!$pedidoAlmacenId) {
                Log::info('No se puede notificar incidente al almacén: pedido_id no encontrado', [
                    'envio_id' => $envio->id,
                ]);
                return false;
            }

            $apiUrl = config('services.almacen.api_url', env('ALMACEN_API_URL', 'http://localhost:8002/api'));
            $endpoint = "{$apiUrl}/pedidos/{$pedidoAlmacenId}/incidente";

            $data = [
                'envio_id' => $envio->id,
                'envio_codigo' => $envio->codigo,
                'incidente_id' => $incidente->id,
                'tipo_incidente' => $incidente->tipo_incidente,
                'descripcion' => $incidente->descripcion,
                'accion' => $incidente->accion,
                'transportista' => [
                    'id' => $incidente->transportista->id ?? null,
                    'nombre' => $incidente->transportista->name ?? null,
                ],
                'fecha_reporte' => $incidente->fecha_reporte->toIso8601String(),
                'ubicacion' => [
                    'lat' => $incidente->ubicacion_lat,
                    'lng' => $incidente->ubicacion_lng,
                ],
            ];

            $response = Http::timeout(10)->post($endpoint, $data);

            if ($response->successful()) {
                $incidente->notificado_almacen = true;
                $incidente->save();
                
                Log::info('✅ Incidente notificado al almacén', [
                    'incidente_id' => $incidente->id,
                    'pedido_id' => $pedidoAlmacenId,
                ]);
                return true;
            } else {
                Log::warning('Error al notificar incidente al almacén', [
                    'incidente_id' => $incidente->id,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
                return false;
            }
        } catch (\Exception $e) {
            Log::error('Error al notificar incidente al almacén', [
                'incidente_id' => $incidente->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
