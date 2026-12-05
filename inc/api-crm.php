<?php
/**
 * Cliente HTTP del CRM y ajustes del tema.
 *
 * Todas las llamadas al CRM pasan por cita_comparendo_api() para tener un
 * único punto de timeout, cabeceras y traducción de errores.
 *
 * @package Cita_Comparendo
 */

if (! defined('ABSPATH')) {
    exit;
}

if (! defined('CITA_COMPARENDO_CRM_URL')) {
    define('CITA_COMPARENDO_CRM_URL', 'https://crm.motordigital.co');
}

/**
 * ¿Es una URL de CRM válida? Solo https y host público.
 *
 * Se usa tanto al guardar el ajuste como al leerlo, para que
 * cita_comparendo_crm_url() nunca devuelva http, localhost ni IPs privadas.
 *
 * @param mixed $url URL a validar.
 * @return bool
 */
function cita_comparendo_url_crm_valida($url)
{
    if (! is_string($url) || '' === trim($url)) {
        return false;
    }

    $partes = wp_parse_url(trim($url));

    if (! is_array($partes) || empty($partes['scheme']) || empty($partes['host'])) {
        return false;
    }

    if ('https' !== strtolower((string) $partes['scheme'])) {
        return false;
    }

    if (! empty($partes['user']) || ! empty($partes['pass'])) {
        return false;
    }

    $host = strtolower((string) $partes['host']);
    $host_ip = trim($host, '[]');

    if (filter_var($host_ip, FILTER_VALIDATE_IP)) {
        return (bool) filter_var(
            $host_ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }

    if (in_array($host, array('localhost', 'localhost.localdomain'), true)) {
        return false;
    }

    // Host de una sola etiqueta (intranet) o TLD inválido.
    if (false === strpos($host, '.') || ! preg_match('/\.[a-z0-9-]{2,}$/i', $host)) {
        return false;
    }

    return true;
}

/**
 * URL base del CRM, sin barra final. Siempre https y host público.
 *
 * @return string
 */
function cita_comparendo_crm_url()
{
    $url = get_option('cita_crm_url', CITA_COMPARENDO_CRM_URL);
    $url = is_string($url) ? trim($url) : '';

    if (! cita_comparendo_url_crm_valida($url)) {
        $url = CITA_COMPARENDO_CRM_URL;
    }

    /**
     * Permite cambiar la URL del CRM sin tocar ajustes (entornos de prueba).
     *
     * @param string $url URL base.
     */
    $url = (string) apply_filters('cita_comparendo_crm_url', $url);

    if (! cita_comparendo_url_crm_valida($url)) {
        $url = CITA_COMPARENDO_CRM_URL;
    }

    return untrailingslashit($url);
}

/**
 * Slug del formulario que se carga en el modal de la landing.
 *
 * Vacío por defecto: sin configurar, el modal muestra el aviso de que no hay
 * formulario y no se carga ningún iframe (evita un 404 dentro del modal).
 *
 * @return string
 */
function cita_comparendo_formulario_slug()
{
    $slug = get_option('cita_formulario_slug', '');

    return is_string($slug) ? sanitize_title($slug) : '';
}

/**
 * URL a la que redirige el flujo del load (modal) tras agendar.
 *
 * Solo lee `cita_redirect_load`. Vacío = no redirigir: el runtime del load
 * muestra su mensaje de confirmación. La compra de paquetes tiene su propia
 * opción (`cita_redirect_gracias`) y no pasa por este helper.
 *
 * @return string URL absoluta o '' si no hay redirect configurado.
 */
function cita_comparendo_redirect()
{
    $redirect = get_option('cita_redirect_load', '');
    $redirect = is_string($redirect) ? trim($redirect) : '';

    /**
     * Permite cambiar la URL de gracias del load.
     *
     * @param string $redirect URL absoluta o '' para no redirigir.
     */
    $redirect = (string) apply_filters('cita_comparendo_redirect', $redirect);

    return '' === trim($redirect) ? '' : esc_url_raw($redirect);
}

/**
 * Máximo de sedes que procesa una sincronización. 0 = sin límite.
 *
 * @return int
 */
function cita_comparendo_sync_limite()
{
    return max(0, (int) get_option('cita_sync_limite', 0));
}

/**
 * Construye la URL de un endpoint del CRM.
 *
 * @param string $ruta Ruta relativa ("/api/...") o URL absoluta.
 * @return string
 */
function cita_comparendo_api_url($ruta)
{
    $ruta = trim((string) $ruta);

    if (preg_match('#^https?://#i', $ruta)) {
        return $ruta;
    }

    return cita_comparendo_crm_url() . '/' . ltrim($ruta, '/');
}

/**
 * Llama a un endpoint del CRM.
 *
 * @param string     $ruta    Ruta relativa al CRM o URL absoluta.
 * @param array|null $payload Datos a enviar. En GET se agregan como query string.
 * @param string     $metodo  GET, POST, PUT, PATCH o DELETE.
 * @param int        $timeout Segundos de espera. Por defecto 20.
 * @return array|WP_Error Arreglo decodificado de la respuesta o WP_Error.
 */
function cita_comparendo_api($ruta, $payload = null, $metodo = 'GET', $timeout = 20)
{
    $metodo = strtoupper((string) $metodo);
    $permitidos = array('GET', 'POST', 'PUT', 'PATCH', 'DELETE');

    if (! in_array($metodo, $permitidos, true)) {
        return new WP_Error(
            'cita_crm_metodo',
            __('Método HTTP no soportado para el CRM.', 'cita-comparendo'),
            array('status' => 500)
        );
    }

    $ruta = trim((string) $ruta);
    if ('' === $ruta) {
        return new WP_Error(
            'cita_crm_ruta',
            __('No se indicó la ruta del CRM a consultar.', 'cita-comparendo'),
            array('status' => 500)
        );
    }

    $url = cita_comparendo_api_url($ruta);

    /**
     * Permite ajustar los argumentos de la petición (pruebas, proxies, etc.).
     *
     * @param array  $args   Argumentos de wp_remote_request().
     * @param string $url    URL final.
     * @param string $metodo Método HTTP.
     */
    $args = apply_filters('cita_comparendo_api_args', array(
        'method'             => $metodo,
        'timeout'            => max(1, (int) $timeout),
        'redirection'        => 0,
        'reject_unsafe_urls' => true,
        'headers'            => array(
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        ),
    ), $url, $metodo);

    if (is_array($payload)) {
        if ('GET' === $metodo) {
            $url = add_query_arg(array_map('strval', $payload), $url);
        } else {
            $cuerpo = wp_json_encode($payload);
            if (false === $cuerpo) {
                return new WP_Error(
                    'cita_crm_payload',
                    __('No se pudo preparar la información para el CRM.', 'cita-comparendo'),
                    array('status' => 500)
                );
            }
            $args['body'] = $cuerpo;
        }
    }

    $respuesta = wp_remote_request($url, $args);

    if (is_wp_error($respuesta)) {
        // El detalle técnico va al log (sin PII ni la URL, que puede llevar token).
        error_log('cita_comparendo_api: error de conexión con el CRM: ' . $respuesta->get_error_message());

        return new WP_Error(
            'cita_crm_conexion',
            __('No se pudo conectar con el CRM.', 'cita-comparendo'),
            array('status' => 502)
        );
    }

    $codigo = (int) wp_remote_retrieve_response_code($respuesta);
    $cuerpo = (string) wp_remote_retrieve_body($respuesta);
    $datos = json_decode($cuerpo, true);

    if ($codigo < 200 || $codigo >= 300) {
        return new WP_Error(
            'cita_crm_http',
            sprintf(
                /* translators: %d: código HTTP. */
                __('El CRM respondió con error HTTP %d.', 'cita-comparendo'),
                $codigo
            ),
            array(
                'status'    => 502,
                'http_code' => $codigo,
                // Solo para uso interno (mensajes de negocio de 400/404).
                'body'      => substr($cuerpo, 0, 2000),
            )
        );
    }

    if (! is_array($datos)) {
        return new WP_Error(
            'cita_crm_json',
            __('El CRM devolvió una respuesta que no es JSON válido.', 'cita-comparendo'),
            array('status' => 502)
        );
    }

    return $datos;
}

/**
 * Clave del transient con las sedes del formulario.
 *
 * @param string $slug Slug del formulario.
 * @return string
 */
function cita_comparendo_formulario_sedes_cache_key($slug)
{
    return 'cita_formulario_sedes_' . $slug;
}

/**
 * Clave del transient que recuerda un fallo al leer las sedes del formulario.
 *
 * Se guarda aparte para no confundir "formulario sin sedes" (lista vacía
 * válida) con "no se pudo consultar" (null) y para no repetir la petición en
 * cada visita mientras el CRM está caído.
 *
 * @param string $slug Slug del formulario.
 * @return string
 */
function cita_comparendo_formulario_sedes_error_key($slug)
{
    return 'cita_formulario_sedes_error_' . $slug;
}

/**
 * Borra la caché de sedes de un formulario concreto.
 *
 * @param string $slug Slug del formulario.
 * @return void
 */
function cita_comparendo_formulario_sedes_limpiar_cache($slug)
{
    $slug = is_string($slug) ? sanitize_title($slug) : '';

    if ('' === $slug) {
        return;
    }

    delete_transient(cita_comparendo_formulario_sedes_cache_key($slug));
    delete_transient(cita_comparendo_formulario_sedes_error_key($slug));
}

/**
 * Invalida la caché al guardar el slug del formulario.
 *
 * Se limpian el valor anterior y el nuevo: si el admin cambia de formulario,
 * el transient del slug viejo quedaría huérfano.
 *
 * @param mixed $old_value Valor anterior.
 * @param mixed $value     Valor nuevo.
 * @return void
 */
function cita_comparendo_formulario_sedes_al_cambiar_slug($old_value, $value)
{
    foreach (array($old_value, $value) as $slug) {
        cita_comparendo_formulario_sedes_limpiar_cache(is_string($slug) ? $slug : '');
    }
}
add_action('update_option_cita_formulario_slug', 'cita_comparendo_formulario_sedes_al_cambiar_slug', 10, 2);

/**
 * Invalida la caché al cambiar la URL del CRM: las sedes vienen de allí.
 *
 * @param mixed $old_value Valor anterior.
 * @param mixed $value     Valor nuevo.
 * @return void
 */
function cita_comparendo_formulario_sedes_al_cambiar_crm_url($old_value, $value)
{
    cita_comparendo_formulario_sedes_limpiar_cache(cita_comparendo_formulario_slug());
}
add_action('update_option_cita_crm_url', 'cita_comparendo_formulario_sedes_al_cambiar_crm_url', 10, 2);

/**
 * Convierte la respuesta del CRM en una lista de ids o en un código de error.
 *
 * @param array $datos Respuesta decodificada del endpoint.
 * @return array{0: int[]|null, 1: string} Ids (o null) y código de error ('' si ok).
 */
function cita_comparendo_formulario_sedes_normalizar($datos)
{
    $flag = null;

    if (isset($datos['Success'])) {
        $flag = $datos['Success'];
    } elseif (isset($datos['success'])) {
        $flag = $datos['success'];
    }

    $ok = (true === $flag || 1 === $flag || '1' === (string) $flag || 'true' === strtolower((string) $flag));

    if (! $ok) {
        return array(null, 'sin_exito');
    }

    if (! isset($datos['sedes']) || ! is_array($datos['sedes'])) {
        return array(null, 'sin_lista');
    }

    $ids = array();

    foreach ($datos['sedes'] as $item) {
        $id = 0;

        if (is_array($item) && isset($item['id']) && is_numeric($item['id'])) {
            $id = (int) $item['id'];
        } elseif (is_numeric($item)) {
            $id = (int) $item;
        }

        if ($id > 0) {
            $ids[$id] = $id;
        }
    }

    $ids = array_values($ids);
    sort($ids);

    return array($ids, '');
}

/**
 * Guarda el error de la consulta y lo registra en el log.
 *
 * El transient evita repetir la llamada en cada visita durante unos minutos y
 * permite que el aviso de administración distinga un 404 de una caída.
 *
 * @param string        $slug    Slug del formulario.
 * @param string        $codigo  Código corto del fallo.
 * @param WP_Error|null $detalle Error original, si lo hay.
 * @return void
 */
function cita_comparendo_formulario_sedes_registrar_error($slug, $codigo, $detalle = null)
{
    $http_code = 0;

    if ($detalle instanceof WP_Error) {
        $datos = $detalle->get_error_data();

        if (is_array($datos) && ! empty($datos['http_code'])) {
            $http_code = (int) $datos['http_code'];
        }
    }

    if ($http_code > 0) {
        $codigo = 'http_' . $http_code;
    }

    set_transient(
        cita_comparendo_formulario_sedes_error_key($slug),
        array(
            'code'      => $codigo,
            'http_code' => $http_code,
            'time'      => time(),
        ),
        5 * MINUTE_IN_SECONDS
    );

    // Sin PII ni cuerpo de la respuesta: solo el slug público y el código.
    error_log('cita_comparendo_formulario_sedes: no se pudo leer el formulario "' . $slug . '" (' . $codigo . ')');
}

/**
 * IDs de las sedes que pertenecen al formulario configurado.
 *
 * Consulta GET /load/engine/{slug}/sedes y cachea la lista durante una hora.
 * Nunca bloquea la landing: si el CRM falla, no responde o devuelve algo que
 * no se entiende, devuelve null para que la vista mantenga el comportamiento
 * anterior (mostrar el botón sin validar).
 *
 * @return int[]|null Lista de ids o null si no hay formulario o falló la consulta.
 */
function cita_comparendo_formulario_sedes()
{
    static $memo = array();

    $slug = cita_comparendo_formulario_slug();

    if ('' === $slug) {
        return null;
    }

    if (array_key_exists($slug, $memo)) {
        return $memo[$slug];
    }

    // Fallo reciente: no volver a castigar la carga de la página.
    if (false !== get_transient(cita_comparendo_formulario_sedes_error_key($slug))) {
        $memo[$slug] = null;

        return null;
    }

    $cacheado = get_transient(cita_comparendo_formulario_sedes_cache_key($slug));

    if (is_array($cacheado)) {
        $memo[$slug] = array_map('intval', $cacheado);

        return $memo[$slug];
    }

    // Timeout corto: esta consulta ocurre en la carga de la landing y un CRM
    // lento no debe retrasar la página. El fallo se cachea unos minutos.
    $respuesta = cita_comparendo_api('/load/engine/' . rawurlencode($slug) . '/sedes', null, 'GET', 5);

    if (is_wp_error($respuesta)) {
        cita_comparendo_formulario_sedes_registrar_error($slug, $respuesta->get_error_code(), $respuesta);
        $memo[$slug] = null;

        return null;
    }

    list($ids, $codigo) = cita_comparendo_formulario_sedes_normalizar($respuesta);

    if (null === $ids) {
        cita_comparendo_formulario_sedes_registrar_error($slug, $codigo);
        $memo[$slug] = null;

        return null;
    }

    set_transient(cita_comparendo_formulario_sedes_cache_key($slug), $ids, HOUR_IN_SECONDS);
    delete_transient(cita_comparendo_formulario_sedes_error_key($slug));

    $memo[$slug] = $ids;

    return $ids;
}

/**
 * Último error conocido al consultar las sedes del formulario.
 *
 * @return array{code: string, http_code: int, time: int}|null
 */
function cita_comparendo_formulario_sedes_error()
{
    $slug = cita_comparendo_formulario_slug();

    if ('' === $slug) {
        return null;
    }

    $error = get_transient(cita_comparendo_formulario_sedes_error_key($slug));

    if (! is_array($error) || empty($error['code'])) {
        return null;
    }

    return array(
        'code'      => (string) $error['code'],
        'http_code' => isset($error['http_code']) ? (int) $error['http_code'] : 0,
        'time'      => isset($error['time']) ? (int) $error['time'] : 0,
    );
}

/**
 * ¿La sede pertenece al formulario configurado?
 *
 * Con $sedes_formulario === null (CRM caído o sin formulario) devuelve true:
 * el tema mantiene el comportamiento anterior y no bloquea el agendamiento.
 *
 * @param string|int $sede_crm         Valor de complemento_iframe.
 * @param int[]|null $sedes_formulario Resultado de cita_comparendo_formulario_sedes().
 * @return bool
 */
function cita_comparendo_formulario_incluye($sede_crm, $sedes_formulario)
{
    $id = is_scalar($sede_crm) ? (int) $sede_crm : 0;

    if ($id <= 0) {
        return false;
    }

    if (null === $sedes_formulario) {
        return true;
    }

    return in_array($id, array_map('intval', (array) $sedes_formulario), true);
}

/**
 * GET /api/obtener-ubicaciones.
 *
 * @return array|WP_Error
 */
function cita_comparendo_api_ubicaciones()
{
    return cita_comparendo_api('/api/obtener-ubicaciones');
}

/**
 * POST /api/verificar-empresa.
 *
 * @param string $tipo_documento Tipo de documento.
 * @param string $documento      Número de documento.
 * @return array|WP_Error
 */
function cita_comparendo_api_verificar_empresa($tipo_documento, $documento)
{
    return cita_comparendo_api('/api/verificar-empresa', array(
        'tipo_documento_empresa' => (string) $tipo_documento,
        'documento_empresa'      => (string) $documento,
    ), 'POST');
}

/**
 * POST /api/registrar-empresa-paquete.
 *
 * @param array $payload Cuerpo que espera el CRM.
 * @return array|WP_Error
 */
function cita_comparendo_api_registrar_paquete(array $payload)
{
    return cita_comparendo_api('/api/registrar-empresa-paquete', $payload, 'POST');
}
