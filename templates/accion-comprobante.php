<?php
$_SESSION['acciones_comprobante_csrf'] ??= bin2hex(random_bytes(32));
$eliminarComprobante = $accionComprobante === 'eliminar';
$tituloAccionComprobante = $eliminarComprobante ? 'Eliminar complemento pendiente' : 'Enviar PDF y XML por correo';
?>
<form class="d-inline js-accion-comprobante" action="api/acciones-comprobante.php" method="post">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['acciones_comprobante_csrf']) ?>">
    <input type="hidden" name="id" value="<?= (int) $idComprobante ?>">
    <input type="hidden" name="tipo" value="<?= htmlspecialchars($tipoComprobante) ?>">
    <input type="hidden" name="accion" value="<?= htmlspecialchars($accionComprobante) ?>">
    <button class="btn btn-sm <?= $eliminarComprobante ? 'btn-soft-danger' : 'btn-soft-secondary' ?>" type="submit"
        title="<?= $tituloAccionComprobante ?>" aria-label="<?= $tituloAccionComprobante ?>">
        <i data-lucide="<?= $eliminarComprobante ? 'trash-2' : 'mail' ?>" class="fs-16"></i>
    </button>
</form>
