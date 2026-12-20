<?php

namespace Apps\Tournaments\Controllers;

use Apollo\Core\Container\Container;
use Apollo\Core\Http\Controller;
use Apollo\Core\Validation\ValidationException;
use Apps\Tournaments\Services\TeamService;

class TeamController extends Controller
{
    public function __construct(Container $container, private TeamService $teams)
    {
        parent::__construct($container);
    }

    public function index()
    {
        try {
            return $this->json([
                'success' => true,
                'data' => $this->teams->list($this->request->query('q')),
            ]);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudieron listar los equipos', 'message' => $e->getMessage()], 500);
        }
    }

    /** Equipos propios del actor (capitán): alta libre fuera de torneos. */
    public function mine()
    {
        try {
            return $this->json([
                'success' => true,
                'data' => $this->teams->listMine($this->actorId()),
            ]);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudieron listar tus equipos', 'message' => $e->getMessage()], 500);
        }
    }

    public function show($id)
    {
        try {
            $team = $this->teams->show((int) $id);
            if (!$team) {
                return $this->json(['error' => 'Equipo no encontrado'], 404);
            }
            return $this->json(['success' => true, 'data' => $team]);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudo obtener el equipo', 'message' => $e->getMessage()], 500);
        }
    }

    public function store()
    {
        try {
            $body = $this->body();
            $data = $this->validate($body, [
                'name'     => 'required|string|max:100',
                'contact'  => 'nullable|string|max:255',
                'owner_name'  => 'nullable|string|max:150',
                'owner_email' => 'nullable|email|max:255',
                // Regex en vez de max: el validador interpreta strings numéricos
                // como número y rechazaría teléfonos solo-dígitos (p. ej. 600111222).
                'owner_phone' => ['nullable', 'string', 'regex:/^\+?[0-9][0-9\s().-]{5,29}$/'],
                'image'    => 'nullable|string|max:500',
                'formation' => 'nullable|string|max:20',
                'captains' => 'nullable|array',
                'players'  => 'nullable|array',
            ]);
            // `validated()` descarta los arrays vacíos por `nullable`: conservar
            // un `captains: []` explícito (alta sin dueño) para el servicio.
            if (array_key_exists('captains', $body) && is_array($body['captains'])) {
                $data['captains'] = $body['captains'];
            }
            $team = $this->teams->create($this->actorId(), $data);
            return $this->json(['success' => true, 'data' => $team, 'message' => 'Equipo creado'], 201);
        } catch (ValidationException $e) {
            return $this->json(['error' => 'Validación', 'errors' => $e->errors()], 422);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => 'Validación', 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], (int) $e->getCode() ?: 403);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudo crear el equipo', 'message' => $e->getMessage()], 500);
        }
    }

    public function update($id)
    {
        try {
            if (!$this->canManage((int) $id)) {
                return $this->json([
                    'error' => 'Forbidden',
                    'message' => 'Solo el capitán, el organizador de un torneo con el equipo inscrito o un administrador puede actualizarlo',
                ], 403);
            }

            $body = $this->body();
            $data = $this->validate($body, [
                'name'     => 'sometimes|string|max:100',
                'contact'  => 'sometimes|nullable|string|max:255',
                'owner_name'  => 'sometimes|nullable|string|max:150',
                'owner_email' => 'sometimes|nullable|email|max:255',
                'owner_phone' => ['sometimes', 'nullable', 'string', 'regex:/^\+?[0-9][0-9\s().-]{5,29}$/'],
                'image'    => 'sometimes|nullable|string|max:500',
                'formation' => 'sometimes|nullable|string|max:20',
                'captains' => 'sometimes|nullable|array',
                'players'  => 'sometimes|nullable|array',
            ]);
            // `nullable` descarta los vacíos de `validated()`: conservar una
            // formación null explícita (volver al tablero automático).
            if (array_key_exists('formation', $body)) {
                $data['formation'] = $body['formation'];
            }
            $team = $this->teams->update($this->actorId(), (int) $id, $data);
            if (!$team) {
                return $this->json(['error' => 'Equipo no encontrado'], 404);
            }
            return $this->json(['success' => true, 'data' => $team, 'message' => 'Equipo actualizado']);
        } catch (ValidationException $e) {
            return $this->json(['error' => 'Validación', 'errors' => $e->errors()], 422);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => 'Validación', 'message' => $e->getMessage()], 400);
        } catch (\RuntimeException $e) {
            return $this->json(['error' => $e->getMessage()], (int) $e->getCode() ?: 403);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudo actualizar el equipo', 'message' => $e->getMessage()], 500);
        }
    }

    public function destroy($id)
    {
        try {
            if (!$this->canManage((int) $id)) {
                return $this->json([
                    'error' => 'Forbidden',
                    'message' => 'Solo el capitán, el organizador de un torneo con el equipo inscrito o un administrador puede eliminarlo',
                ], 403);
            }

            if (!$this->teams->delete($this->actorId(), (int) $id)) {
                return $this->json(['error' => 'Equipo no encontrado'], 404);
            }
            return $this->json(['success' => true, 'message' => 'Equipo eliminado']);
        } catch (\Throwable $e) {
            return $this->json(['error' => 'No se pudo eliminar el equipo', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Ownership (R-PERIM-02): capitán del equipo, organizador de un torneo
     * donde el equipo está inscrito/participa, o admin.
     */
    protected function canManage(int $teamId): bool
    {
        return $this->isAdmin() || $this->teams->canManage($teamId, $this->actorId());
    }

    protected function isAdmin(): bool
    {
        return $this->request->user()?->isAdmin() === true;
    }

    protected function actorId(): int
    {
        return (int) $this->request->user()->id;
    }

    protected function body(): array
    {
        return $this->request->json() ?? [];
    }
}