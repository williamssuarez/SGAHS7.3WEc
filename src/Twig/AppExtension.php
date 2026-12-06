<?php
// src/Twig/AppExtension.php

namespace App\Twig;

use App\Controller\TurnoDoctorController;
use App\Entity\StatusRecord;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class AppExtension extends AbstractExtension
{
    private RequestStack $requestStack;
    private EntityManagerInterface $entityManager;
    /** @var array<int, array<string, ?string>|false> */
    private array $userDisplayCache = [];

    public function __construct(RequestStack $requestStack, EntityManagerInterface $entityManager)
    {
        $this->requestStack = $requestStack;
        $this->entityManager = $entityManager;
    }

    public function getFilters(): array
    {
        return [
            // Registers a new filter named 'calculate_age' that calls the 'calculateAge' method
            new TwigFilter('calculate_age', $this->calculateAge(...)),
            new TwigFilter('time_ago', $this->getTimeAgo(...)),
            new TwigFilter('public_username', $this->getPublicUsername(...)),
            new TwigFilter('doctor_username', $this->getDoctorUsername(...)),
            new TwigFilter('public_username_email', $this->getPublicUsernameAndEmail(...)),
            new TwigFilter('filter_severity', $this->filterSeverity(...)),
            new TwigFilter('time_since', $this->getTimeSince(...)),
            new TwigFilter('status_badge', $this->formatStatusBadge(...), ['is_safe' => ['html']]),
            new TwigFilter('user_badges', $this->getUserBadges(...)),
            new TwigFilter('primary_role_label', $this->getPrimaryRoleLabel(...)),
            new TwigFilter('primary_role_icon', $this->getPrimaryRoleIcon(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('is_active', $this->isActive(...)),
            new TwigFunction('is_tree_active', $this->isTreeActive(...)),
            new TwigFunction('specialty_color', $this->getSpecialtyColor(...)),
        ];
    }

    public function getSpecialtyColor(string $specialtyName): array
    {
        return TurnoDoctorController::resolveSpecialtyColor($specialtyName);
    }

    /**
     * Calculates the age based on a given date of birth.
     *
     * @param \DateTimeInterface|null $dateOfBirth The date of birth (DateTimeInterface object).
     * @return string The calculated age or an error message.
     */
    public function calculateAge(?\DateTimeInterface $dateOfBirth): string
    {
        if (!$dateOfBirth) {
            return 'N/D'; // Not Defined or Not Available
        }

        try {
            // Get the current date
            $now = new \DateTimeImmutable();

            // Calculate the difference between now and the birthdate
            $interval = $now->diff($dateOfBirth);

            // Return the difference in years
            return $interval->y;

        } catch (\Exception $e) {
            return 'Error';
        }
    }

    /**
     * Calculates the human-readable time elapsed since the given date. (e.g., "Hace 2 días")
     *
     * @param \DateTimeInterface|null $dateTime The date to compare against the present.
     * @return string
     */
    public function getTimeAgo(?\DateTimeInterface $dateTime): string
    {
        if (!$dateTime) {
            return 'N/D';
        }

        $now = new \DateTimeImmutable();
        $interval = $now->diff($dateTime);

        $unit = '';
        $value = 0;

        // Check years
        if ($interval->y >= 1) {
            $value = $interval->y;
            $unit = ($value === 1) ? 'año' : 'años';
        }
        // Check months
        elseif ($interval->m >= 1) {
            $value = $interval->m;
            $unit = ($value === 1) ? 'mes' : 'meses';
        }
        // Check days
        elseif ($interval->d >= 1) {
            $value = $interval->d;
            $unit = ($value === 1) ? 'día' : 'días';
        }
        // Check hours
        elseif ($interval->h >= 1) {
            $value = $interval->h;
            $unit = ($value === 1) ? 'hora' : 'horas';
        }
        // Check minutes
        elseif ($interval->i >= 1) {
            $value = $interval->i;
            $unit = ($value === 1) ? 'minuto' : 'minutos';
        }
        // Check seconds (or just return 'just now')
        else {
            return 'un momento';
        }

        // Return the final formatted string
        return sprintf('Hace %d %s', $value, $unit);
    }

    /**
     * Resuelve datos escalares del usuario (incluyendo cuentas inactivas/bloqueadas) con memoización por request.
     *
     * @return array{email: string, intNombre: ?string, intApellido: ?string, extNombre: ?string, extApellido: ?string}|null
     */
    private function resolveUserDisplayData(int $id): ?array
    {
        if (array_key_exists($id, $this->userDisplayCache)) {
            $cached = $this->userDisplayCache[$id];
            return $cached === false ? null : $cached;
        }

        $row = $this->entityManager->createQueryBuilder()
            ->select(
                'u.email AS email',
                'ip.nombre AS intNombre',
                'ip.apellido AS intApellido',
                'ep.nombre AS extNombre',
                'ep.apellido AS extApellido'
            )
            ->from(User::class, 'u')
            ->leftJoin('u.internalProfile', 'ip')
            ->leftJoin('u.externalProfile', 'ep')
            ->where('u.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        $this->userDisplayCache[$id] = $row ?? false;

        return $row;
    }

    /**
     * Returns a username string with it's email by a specific id.
     *
     * @param int|null $id The id to search
     * @return string
     */
    public function getPublicUsername(?int $id): string
    {
        if (!$id) {
            return 'No encontrado';
        }

        if ($id == -1) {
            return 'Sistema';
        }

        $data = $this->resolveUserDisplayData($id);
        if (!$data) {
            return sprintf('Usuario eliminado (#%d)', $id);
        }

        if ($data['extNombre'] !== null || $data['extApellido'] !== null) {
            return sprintf('usuario externo %s %s', $data['extNombre'] ?? '', $data['extApellido'] ?? '');
        }

        if ($data['intNombre'] !== null || $data['intApellido'] !== null) {
            return sprintf('usuario %s %s', $data['intNombre'] ?? '', $data['intApellido'] ?? '');
        }

        return (string) ($data['email'] ?? ('Usuario #' . $id));
    }

    /**
     * Returns a username string with Dr at the begining by a specific id.
     *
     * @param int|null $id The id to search
     * @return string
     */
    public function getDoctorUsername(?int $id): string
    {
        if (!$id) {
            return 'No encontrado';
        }

        if ($id == -1) {
            return 'Sistema';
        }

        $data = $this->resolveUserDisplayData($id);
        if (!$data) {
            return sprintf('Usuario eliminado (#%d)', $id);
        }

        if ($data['extNombre'] !== null || $data['extApellido'] !== null) {
            return 'El usuario no es un doctor';
        }

        if ($data['intNombre'] !== null || $data['intApellido'] !== null) {
            return sprintf('Dr(a). %s %s', $data['intNombre'] ?? '', $data['intApellido'] ?? '');
        }

        return (string) ($data['email'] ?? ('Usuario #' . $id));
    }

    /**
     * Returns a username string by a specific id.
     *
     * @param int|null $id The id to search
     * @return string
     */
    public function getPublicUsernameAndEmail(?int $id): string
    {
        if (!$id) {
            return 'No encontrado';
        }

        if ($id == -1) {
            return 'Sistema';
        }

        $data = $this->resolveUserDisplayData($id);
        if (!$data) {
            return sprintf('Usuario eliminado (#%d)', $id);
        }

        if ($data['extNombre'] !== null || $data['extApellido'] !== null) {
            return sprintf('%s %s (Externo - %s)', $data['extNombre'] ?? '', $data['extApellido'] ?? '', $data['email'] ?? '');
        }

        if ($data['intNombre'] !== null || $data['intApellido'] !== null) {
            return sprintf('%s %s (Interno - %s)', $data['intNombre'] ?? '', $data['intApellido'] ?? '', $data['email'] ?? '');
        }

        return (string) ($data['email'] ?? ('Usuario #' . $id));
    }

    /**
     * Returns a severity string.
     *
     * @param string|null $severity The value to filter
     * @return string
     */
    public function filterSeverity(?string $severity): string
    {
        if (!$severity) {
            return 'No encontrado';
        }

        switch ($severity) {
            case 'min':
                $name = '<span class="badge rounded-pill text-bg-secondary">Minima</span>';
                break;
            case 'mod':
                $name = '<span class="badge rounded-pill text-bg-warning">Moderada</span>';
                break;
            case 'sev':
                $name = '<span class="badge rounded-pill text-bg-danger">Severa</span>';
                break;
            default: $name = 'No encontrado';
        }

        // Return the final formatted string
        return $name;
    }

    /**
     * Calculates the human-readable time elapsed since the given date. (e.g., "Desde Noviembre 2025")
     *
     * @param \DateTimeInterface|null $dateTime The date to compare against the present.
     * @return string
     */
    public function getTimeSince(?\DateTimeInterface $dateTime): string
    {
        if (!$dateTime) {
            return 'N/D';
        }

        $locale = 'es_ES';
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, null, null, 'MMMM YYYY');
        $period = $formatter->format($dateTime);

        // Return the final formatted string
        return $period;
    }

    /**
     * Checks if the current route matches any of the given routes.
     * Use this to apply the 'active' class to an <a> or <li> element.
     *
     * @param string|array $routes The route name(s) to check against.
     * @param string $class The class name to return (e.g., 'active').
     * @return string The class name or an empty string.
     */
    public function isActive($routes, string $class = 'active'): string
    {
        $currentRoute = $this->requestStack->getCurrentRequest()?->get('_route');

        if (!is_array($routes)) {
            $routes = [$routes];
        }

        if (in_array($currentRoute, $routes)) {
            return $class;
        }

        return '';
    }

    /**
     * Checks if any route in the list is active, used for AdminLTE tree-view state.
     *
     * @param array $childRoutes A list of route names inside the tree.
     * @return string 'menu-open' or an empty string.
     */
    public function isTreeActive(array $childRoutes): string
    {
        // Reuse the isActive logic, but set 'menu-open' and 'active' on the parent
        $currentRoute = $this->requestStack->getCurrentRequest()?->get('_route');

        if (in_array($currentRoute, $childRoutes)) {
            // Must return both for the parent <li>: 'active' for highlight, 'menu-open' for expanded state
            return 'menu-open';
        }

        return '';
    }

    /**
     * Returns badges depending on the record's status
     *
     * @param StatusRecord|null $status
     * @return string
     */
    public function formatStatusBadge(?StatusRecord $status): string
    {
        if (!$status) {
            return '<span class="apple-role-pill text-bg-secondary"><i class="bi bi-question-circle"></i> Desconocido</span>';
        }

        $codigo = $status->getCodigo();
        $titulo = $status->getTitulo();

        // Match the specific codes from your image_76f6a7.png database table
        return match ($codigo) {
            'ACTRECORD'  => sprintf('<span class="apple-role-pill text-bg-success"><i class="bi bi-check-circle-fill"></i> %s</span>', $titulo),
            'REMRECORD'  => sprintf('<span class="apple-role-pill text-bg-danger"><i class="bi bi-trash-fill"></i> %s</span>', $titulo),
            'DISHRECORD' => sprintf('<span class="apple-role-pill text-bg-secondary"><i class="bi bi-slash-circle"></i> %s</span>', $titulo),
            'NEXPREC'    => sprintf('<span class="apple-role-pill text-bg-warning"><i class="bi bi-clock-history"></i> %s</span>', $titulo),
            'NLOKREC'    => sprintf('<span class="apple-role-pill text-bg-dark"><i class="bi bi-lock-fill"></i> %s</span>', $titulo),
            'CEXPREC'    => sprintf('<span class="apple-role-pill text-bg-warning"><i class="bi bi-key-fill"></i> %s</span>', $titulo),
            default      => sprintf('<span class="apple-role-pill text-bg-secondary">%s</span>', $titulo),
        };
    }

    public function getUserBadges(array $roles): array
    {
        $badgeMap = [
            'ROLE_ADMIN'            => ['label' => 'Administrador', 'class' => 'text-bg-dark'],
            'ROLE_RECEPTIONIST'     => ['label' => 'Admisión',      'class' => 'text-bg-info'],
            'ROLE_NURSE'            => ['label' => 'Enfermería',    'class' => 'text-bg-warning'],
            'ROLE_ER_NURSE'         => ['label' => 'Enf. Emergencias','class' => 'text-bg-danger'],
            'ROLE_DOCTOR'           => ['label' => 'Doctor',        'class' => 'text-bg-primary'],
            'ROLE_ER_DOCTOR'        => ['label' => 'Emergencias',   'class' => 'text-bg-danger'],
            'ROLE_ANESTHESIOLOGIST' => ['label' => 'Anestesiólogo', 'class' => 'text-bg-secondary'],
            'ROLE_SURGEON'          => ['label' => 'Cirujano',      'class' => 'text-bg-success'],
            'ROLE_ADMIN_QUIROFANO'  => ['label' => 'Dir. Quirófano','class' => 'text-bg-dark'],
        ];

        $badges = [];

        foreach ($roles as $role) {
            if (isset($badgeMap[$role])) {
                $badges[] = $badgeMap[$role];
            }
        }

        // Optional: If they have no mapped roles, return a fallback
        // (though internal users should always have at least one)
        if (empty($badges)) {
            $badges[] = ['label' => 'Usuario', 'class' => 'text-bg-secondary'];
        }

        return $badges;
    }

    public function getPrimaryRoleLabel(mixed $userOrRoles): string
    {
        if ($userOrRoles instanceof User) {
            return $userOrRoles->getDisplayRoleLabel();
        }

        if (is_array($userOrRoles)) {
            return User::resolveRoleLabel($userOrRoles);
        }

        return 'Paciente';
    }

    public function getPrimaryRoleIcon(mixed $userOrRoles): string
    {
        if ($userOrRoles instanceof User) {
            return $userOrRoles->getDisplayRoleIcon();
        }

        if (is_array($userOrRoles)) {
            return User::resolveRoleIcon($userOrRoles);
        }

        return 'bi-heart-pulse-fill';
    }
}
