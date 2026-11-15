<?php
require_once '../models/Auditoria.php';

class AuditoriaController {
    private $modelo;

    public function __construct($conexion) {
        $this->modelo = new Auditoria($conexion);
    }

    public function index() {
        if (session_status() === PHP_SESSION_NONE) { session_start(); }
        $idEmpresaActiva = $_SESSION['idEmpresa'] ?? 0;

        $fechaInicio = $_GET['fecha_inicio'] ?? date('Y-m-01');
        $fechaFin = $_GET['fecha_fin'] ?? date('Y-m-t');

        $partes = $this->modelo->obtenerHorasPartes($idEmpresaActiva, $fechaInicio, $fechaFin);
        $albaranes = $this->modelo->obtenerHorasAlbaranes($idEmpresaActiva, $fechaInicio, $fechaFin);

        // 1. Preparar las líneas calculando sus minutos totales (MIXTO)
        foreach ($partes as &$p) {
            // Los partes usan horaDesde y horaHasta
            $p['minutos_totales'] = $this->calcularDiferenciaMinutos($p['horaDesde'], $p['horaHasta']);
            $p['minutos_restantes'] = $p['minutos_totales'];
            $p['solapes'] = []; 
        }
        foreach ($albaranes as &$a) {
            // Los albaranes usan la nueva columna duracion
            $a['minutos_totales'] = $this->duracionAMinutos($a['duracion'] ?? '00:00');
            $a['minutos_restantes'] = $a['minutos_totales'];
            $a['solapes'] = [];
        }
        unset($p, $a);

        // 2. Cruzar líneas buscando coincidencias exactas por bloque de trabajo
        foreach ($partes as &$p) {
            foreach ($albaranes as &$a) {
                
                $mismoPuesto = trim(strtolower($p['categoriaProfesional'] ?? '')) === trim(strtolower($a['categoriaProfesional'] ?? ''));
                $mismoVehiculo = trim(strtolower($p['vehiculoUtilizado'] ?? '')) === trim(strtolower($a['vehiculoUtilizado'] ?? ''));

                if ($p['fecha'] === $a['fecha'] && 
                    $p['idEmpleado'] === $a['idEmpleado'] && 
                    $p['idCliente'] === $a['idCliente'] &&
                    $mismoPuesto && 
                    $mismoVehiculo && 
                    $p['minutos_restantes'] > 0 && 
                    $a['minutos_restantes'] > 0) {
                    
                    // Restamos la cantidad de minutos comunes entre ambas líneas
                    $minutosACruzar = min($p['minutos_restantes'], $a['minutos_restantes']);
                    
                    if ($minutosACruzar > 0) {
                        $p['minutos_restantes'] -= $minutosACruzar;
                        $a['minutos_restantes'] -= $minutosACruzar;
                        $p['solapes'][] = "Albarán Nº {$a['numAlbaran']}";
                        $a['solapes'][] = "Parte #{$p['idDocumento']}";
                    }
                }
            }
        }
        unset($p, $a);

        // 3. Generar Inconsistencias (Aquellas líneas a las que les sobren minutos por cruzar)
        $inconsistencias = [];

        // A. PARTES (Se ha reportado tiempo que no se ha facturado)
        foreach ($partes as $p) {
            if ($p['minutos_restantes'] > 2) { 
                $faltan = $this->formatearMinutos($p['minutos_restantes']);
                $total = $this->formatearMinutos($p['minutos_totales']);
                $horario = substr($p['horaDesde'], 0, 5) . ' a ' . substr($p['horaHasta'], 0, 5); // Formato clásico para Partes
                $vehiculo = !empty($p['vehiculoUtilizado']) ? " [{$p['vehiculoUtilizado']}]" : "";
                $puesto = $p['categoriaProfesional'] ?? 'Sin Categoría';

                $inconsistencias[] = [
                    'tipo' => 'warning',
                    'alerta' => 'FALTA FACTURAR',
                    'linea_horario' => "Horario: " . $horario,
                    'linea_detalle' => "{$puesto}{$vehiculo}",
                    'razon' => "El empleado trabajó este tiempo (Parte), pero faltan horas por facturar en el Albarán.",
                    'pendiente' => $faltan,
                    'total_original' => $total,
                    'solapes' => array_unique($p['solapes']),
                    'fecha' => $p['fecha'],
                    'empleado' => trim($p['nombre'] . ' ' . $p['apellido1']),
                    'cliente' => $p['cliente'],
                    'documento' => 'Parte #' . $p['idDocumento'],
                    'enlace' => "/index.php?controller=partes&action=ver&id=" . $p['idDocumento'],
                    'texto_enlace' => "Revisar Parte"
                ];
            }
        }

        // B. ALBARANES (Se ha facturado más tiempo del que se reportó en los partes)
        foreach ($albaranes as $a) {
            if ($a['minutos_restantes'] > 2) {
                $sobran = $this->formatearMinutos($a['minutos_restantes']);
                $total = $this->formatearMinutos($a['minutos_totales']);
                $horario = $this->formatearDuracionStr($a['duracion']); // Formato duración para Albaranes
                $vehiculo = !empty($a['vehiculoUtilizado']) ? " [{$a['vehiculoUtilizado']}]" : "";
                $puesto = $a['categoriaProfesional'] ?? 'Sin Categoría';

                $inconsistencias[] = [
                    'tipo' => 'danger',
                    'alerta' => 'EXCESO DE FACTURACIÓN',
                    'linea_horario' => "Duración facturada: " . $horario,
                    'linea_detalle' => "{$puesto}{$vehiculo}",
                    'razon' => "Se ha facturado este tiempo (Albarán), pero no hay horas suficientes que lo justifiquen en el Parte.",
                    'pendiente' => $sobran,
                    'total_original' => $total,
                    'solapes' => array_unique($a['solapes']),
                    'fecha' => $a['fecha'],
                    'empleado' => trim($a['nombre'] . ' ' . $a['apellido1']),
                    'cliente' => $a['cliente'],
                    'documento' => 'Albarán Nº ' . $a['numAlbaran'],
                    'enlace' => "/index.php?controller=albaran&action=ver&id=" . $a['idDocumento'],
                    'texto_enlace' => "Revisar Albarán"
                ];
            }
        }

        usort($inconsistencias, function($a, $b) {
            return strtotime($a['fecha']) - strtotime($b['fecha']);
        });

        $contenido_vista = '../views/auditoria/index.php';
        require_once '../views/layout/master.php';
    }

    // Funciones auxiliares para trabajar con duraciones y franjas
    private function calcularDiferenciaMinutos($inicio, $fin) {
        $s = strtotime($inicio);
        $e = strtotime($fin);
        if ($e <= $s) $e += 86400; // Cruce de medianoche
        return floor(($e - $s) / 60);
    }

    private function duracionAMinutos($duracion) {
        $partes = explode(':', $duracion);
        $h = isset($partes[0]) ? (int)$partes[0] : 0;
        $m = isset($partes[1]) ? (int)$partes[1] : 0;
        return ($h * 60) + $m;
    }
    
    private function formatearDuracionStr($duracion) {
        if (empty($duracion)) return '00h 00m';
        $partes = explode(':', $duracion);
        $h = isset($partes[0]) ? $partes[0] : '00';
        $m = isset($partes[1]) ? $partes[1] : '00';
        return "{$h}h {$m}m";
    }

    private function formatearMinutos($minutos_totales) {
        $horas = floor($minutos_totales / 60);
        $minutos = $minutos_totales % 60;
        return $horas . 'h ' . ($minutos > 0 ? $minutos . 'm' : '00m');
    }
}
?>