<?php

namespace App\Repository;

use App\Entity\StatusRecord;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Doctrine\ORM\Query\ResultSetMappingBuilder;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user_internal's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    public function getActivesInternalsforTable()
    {
        // Fetch the statuses
        $statusRepo = $this->getEntityManager()->getRepository(StatusRecord::class);
        $activeStatus = $statusRepo->getActive();
        $lockedStatus = $statusRepo->getLockedUser();

        $qb = $this->createQueryBuilder('u');

        return $qb
            ->where('u.status IN (:statuses)')
            ->setParameter('statuses', [$activeStatus, $lockedStatus])
            // Group all the OR conditions cleanly using Doctrine's Expr class
            ->andWhere(
                $qb->expr()->orX(
                    'CAST(u.roles AS text) LIKE :role_admin',
                    'CAST(u.roles AS text) LIKE :role_receptionist',
                    'CAST(u.roles AS text) LIKE :role_nurse',
                    'CAST(u.roles AS text) LIKE :role_er_nurse',
                    'CAST(u.roles AS text) LIKE :role_doctor',
                    'CAST(u.roles AS text) LIKE :role_er_doctor',
                    'CAST(u.roles AS text) LIKE :role_anesthesiologist',
                    'CAST(u.roles AS text) LIKE :role_surgeon',
                    'CAST(u.roles AS text) LIKE :role_admin_quirofano'
                )
            )
            ->setParameter('role_admin', '%"ROLE_ADMIN"%')
            ->setParameter('role_receptionist', '%"ROLE_RECEPTIONIST"%')
            ->setParameter('role_nurse', '%"ROLE_NURSE"%')
            ->setParameter('role_er_nurse', '%"ROLE_ER_NURSE"%')
            ->setParameter('role_doctor', '%"ROLE_DOCTOR"%')
            ->setParameter('role_er_doctor', '%"ROLE_ER_DOCTOR"%')
            ->setParameter('role_anesthesiologist', '%"ROLE_ANESTHESIOLOGIST"%')
            ->setParameter('role_surgeon', '%"ROLE_SURGEON"%')
            ->setParameter('role_admin_quirofano', '%"ROLE_ADMIN_QUIROFANO"%')
            ->orderBy('u.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function getActivesDoctorsforTable()
    {
        // 1. Get the Status ID (Since we are writing raw SQL, we need the ID, not the object)
        $activeStatusId = $this->getEntityManager()
            ->getRepository(StatusRecord::class)
            ->getActive()
            ->getId();

        // 2. Setup the Mapping (Tell Doctrine how to map the raw SQL result back to your User entity)
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(\App\Entity\User::class, 'u');

        // 3. Write the Raw SQL with the ::text cast
        // Note: 'app_user' is the table name in DB. Check if yours is 'user' or 'app_user'
        $sql = "
        SELECT u.* FROM app_user u
        WHERE u.status_id = :sts
        AND (u.roles::text LIKE :role_doctor OR u.roles::text LIKE :role_er_doctor OR u.roles::text LIKE :role_doctor_quirofano)
    ";

        // 4. Create and Run the Query
        $query = $this->getEntityManager()->createNativeQuery($sql, $rsm);

        $query->setParameter('sts', $activeStatusId);
        $query->setParameter('role_doctor', '%"ROLE_DOCTOR"%');
        $query->setParameter('role_er_doctor', '%"ROLE_ER_DOCTOR"%');
        $query->setParameter('role_doctor_quirofano', '%"ROLE_DOCTOR_QUIROFANO"%');

        return $query->getResult();
    }

    public function getAllExternalsforTable()
    {
        // 1. Get the Status ID (Since we are writing raw SQL, we need the ID, not the object)
        /*$activeStatusId = $this->getEntityManager()
            ->getRepository(StatusRecord::class)
            ->getActive()
            ->getId();*/

        // 2. Setup the Mapping (Tell Doctrine how to map the raw SQL result back to your User entity)
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(\App\Entity\User::class, 'u');

        // 3. Write the Raw SQL with the ::text cast
        $sql = "
        SELECT u.* FROM app_user u
        WHERE (u.roles::text LIKE :role_external)
    ";

        // 4. Create and Run the Query
        $query = $this->getEntityManager()->createNativeQuery($sql, $rsm);

        /*$query->setParameter('sts', $activeStatusId);*/
        $query->setParameter('role_external', '%"ROLE_EXTERNAL"%');

        return $query->getResult();
    }

    /**
     * Búsqueda paginada de usuarios (incluyendo inactivos/bloqueados) para el autocomplete de Auditoría.
     *
     * @return list<User>
     */
    public function searchUsersForAudit(string $term, string $scope = 'all', int $limit = 20): array
    {
        $cleanTerm = mb_strtolower(trim($term));
        $qb = $this->createQueryBuilder('u')
            ->select('u', 'ip', 'ep', 'sts')
            ->leftJoin('u.internalProfile', 'ip')
            ->leftJoin('u.externalProfile', 'ep')
            ->leftJoin('u.status', 'sts')
            ->orderBy('u.id', 'DESC')
            ->setMaxResults($limit);

        if ($scope === 'internal') {
            $qb->andWhere('ip.id IS NOT NULL');
        } elseif ($scope === 'external') {
            $qb->andWhere('ep.id IS NOT NULL');
        } else {
            $qb->andWhere('ip.id IS NOT NULL OR ep.id IS NOT NULL');
        }

        if ($cleanTerm !== '') {
            $like = '%' . $cleanTerm . '%';
            $qb->andWhere(
                $qb->expr()->orX(
                    'LOWER(u.email) LIKE :q',
                    'LOWER(ip.nombre) LIKE :q',
                    'LOWER(ip.apellido) LIKE :q',
                    'LOWER(ip.nroDocumento) LIKE :q',
                    'LOWER(ep.nombre) LIKE :q',
                    'LOWER(ep.apellido) LIKE :q',
                    'LOWER(ep.nroDocumento) LIKE :q'
                )
            )->setParameter('q', $like);
        }

        return $qb->getQuery()->getResult();
    }

    public function formatAuditUserLabel(User $user): string
    {
        if ($user->getExternalProfile()) {
            $fullName = trim(($user->getExternalProfile()->getNombre() ?? '') . ' ' . ($user->getExternalProfile()->getApellido() ?? ''));
            $typeLabel = 'Externo';
        } elseif ($user->getInternalProfile()) {
            $fullName = trim(($user->getInternalProfile()->getNombre() ?? '') . ' ' . ($user->getInternalProfile()->getApellido() ?? ''));
            $typeLabel = 'Interno';
        } else {
            $fullName = $user->getEmail() ?? ('Usuario #' . $user->getId());
            $typeLabel = 'Cuenta';
        }

        $statusCode = $user->getStatus()?->getCodigo();
        $statusSuffix = '';
        if ($statusCode === 'LOCKRECORD') {
            $statusSuffix = ' [Bloqueado]';
        } elseif ($statusCode !== null && $statusCode !== 'ACTRECORD') {
            $statusSuffix = ' [Inactivo]';
        }

        return sprintf('%s (%s - %s)%s', $fullName, $typeLabel, (string) $user->getEmail(), $statusSuffix);
    }
}
