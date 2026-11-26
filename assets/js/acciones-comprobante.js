document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!form.matches('.js-accion-comprobante')) return;
    event.preventDefault();

    const datos = new FormData(form);
    const eliminar = datos.get('accion') === 'eliminar';
    const boton = form.querySelector('button');
    boton.disabled = true;
    try {
        const pregunta = eliminar
            ? '¿Eliminar el complemento pendiente y liberar sus pagos relacionados?'
            : 'Si dejas el campo vacío, se enviará al correo de facturación del cliente.';
        if (window.Swal) {
            const confirmacion = await Swal.fire({
                title: eliminar ? 'Eliminar complemento' : 'Enviar PDF y XML',
                text: pregunta, icon: 'question', showCancelButton: true,
                confirmButtonText: eliminar ? 'Eliminar' : 'Enviar', cancelButtonText: 'Cancelar',
                ...(eliminar ? {} : {
                    input: 'text', inputLabel: 'Correo alternativo (opcional)',
                    inputAttributes: {type: 'email', maxlength: '100'},
                }),
            });
            if (!confirmacion.isConfirmed) return;
            if (!eliminar) datos.set('correo', confirmacion.value || '');
        } else if (eliminar) {
            if (!window.confirm(pregunta)) return;
        } else {
            const correo = window.prompt('Correo alternativo (opcional). ' + pregunta, '');
            if (correo === null) return;
            datos.set('correo', correo);
        }
        const respuesta = await fetch(form.action, {method: 'POST', body: datos, credentials: 'same-origin'});
        const resultado = await respuesta.json();
        if (!respuesta.ok || !resultado.ok) throw new Error(resultado.mensaje || resultado.error || 'No se pudo completar la acción.');
        if (window.Swal) await Swal.fire({text: resultado.mensaje, icon: 'info'});
        else window.alert(resultado.mensaje);
        if (eliminar) window.location.assign('complementos-pago.php');
    } catch (error) {
        if (window.Swal) await Swal.fire({text: error.message, icon: 'error'});
        else window.alert(error.message);
    } finally {
        boton.disabled = false;
    }
});
