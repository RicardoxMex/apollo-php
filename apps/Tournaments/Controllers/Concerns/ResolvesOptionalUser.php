<?php

namespace Apps\Tournaments\Controllers\Concerns;

use Apps\ApolloAuth\Models\User;
use Apps\ApolloAuth\Services\AuthService;

/**
 * Resolución de usuario autenticado en rutas públicas (D-F0-4): si el
 * middleware auth ya lo puso en el request, se reutiliza; si no, valida un
 * Bearer token opcional sin rechazar al anónimo.
 *
 * Compartido por los controllers con lectura pública (SEC-02) para aplicar el
 * gate de visibilidad distinguiendo organizador/admin de anónimo.
 */
trait ResolvesOptionalUser
{
    protected function resolveUser(): ?User
    {
        if ($this->request->hasUser()) {
            return $this->request->user();
        }

        $header = (string) $this->request->header('Authorization', '');
        if (!str_starts_with($header, 'Bearer ')) {
            return null;
        }

        $user = app(AuthService::class)->authenticateFromToken(substr($header, 7));

        if ($user) {
            $this->request->setUser($user);
        }

        return $user;
    }
}
