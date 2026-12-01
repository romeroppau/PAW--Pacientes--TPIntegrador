<?php

// Rutas de la consulta, la factura y el historial clínico (rol 4).
// Contrato en docs/api/contrato-consultas.md. index.php carga todos los archivos de src/rutas/.

$router->post('/api/pacientes/turnos/{id}/atencion', [ConsultaControlador::class, 'iniciarAtencion']);

$router->get('/api/pacientes/consultas/{id}', [ConsultaControlador::class, 'ver']);
$router->put('/api/pacientes/consultas/{id}', [ConsultaControlador::class, 'guardar']);
$router->post('/api/pacientes/consultas/{id}/insumos', [ConsultaControlador::class, 'agregarInsumo']);
$router->post('/api/pacientes/consultas/{id}/productos', [ConsultaControlador::class, 'agregarProducto']);
$router->delete('/api/pacientes/consultas/{id}/insumos/{itemId}', [ConsultaControlador::class, 'quitarInsumo']);
$router->delete('/api/pacientes/consultas/{id}/productos/{itemId}', [ConsultaControlador::class, 'quitarProducto']);
$router->post('/api/pacientes/consultas/{id}/finalizar', [ConsultaControlador::class, 'finalizar']);
$router->get('/api/pacientes/consultas/{id}/factura', [ConsultaControlador::class, 'factura']);
$router->post('/api/pacientes/consultas/{id}/factura/pago', [ConsultaControlador::class, 'pagarFactura']);

$router->get('/api/pacientes/mascotas/{id}/historial', [ConsultaControlador::class, 'historial']);
// Pacientes atendidos (la veterinaria, "Historial clínico"): las mascotas con consultas, de a 20.
$router->get('/api/pacientes/atendidos', [ConsultaControlador::class, 'atendidos']);

// Urgencias (devolución del 29/11): un turno de motivo URGENCIA ya en atención y su consulta.
$router->post('/api/pacientes/urgencias', [UrgenciaControlador::class, 'crear']);
