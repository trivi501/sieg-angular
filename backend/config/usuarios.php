<?php

return [
    /*
     * Contraseña de los usuarios nuevos y la que se asigna al restablecerla (la misma de SIEMG). El usuario queda
     * obligado a cambiarla al iniciar sesión. En producción se define en el .env.
     */
    'password_generica' => env('USUARIOS_PASSWORD_GENERICA', 'Guadalupe2026'),
];
