<?php

namespace App\Repository;

use App\Entity\Audit;
use App\Entity\StatusRecord;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Audit>
 */
class AuditRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Audit::class);
    }

    public function applyHistoryFilters(
        QueryBuilder $qb,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?string $state = null,
        ?string $userId = null,
        string $scope = 'all'
    ): void {
        $qb->where('u.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());

        if ($from !== null && $to !== null) {
            $qb->andWhere('u.created BETWEEN :from AND :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        if ($state !== null && $state !== '' && $state !== 'all') {
            $qb->andWhere('u.tipoAudit = :state')
                ->setParameter('state', $state);
        }

        if ($scope === 'system') {
            $qb->andWhere('u.uidCreate = :sysUid')
                ->setParameter('sysUid', -1);
        } elseif ($scope === 'internal') {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\User usrInt WHERE usrInt.id = u.uidCreate AND usrInt.internalProfile IS NOT NULL)');
        } elseif ($scope === 'external') {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\User usrExt WHERE usrExt.id = u.uidCreate AND usrExt.externalProfile IS NOT NULL)');
        }

        if ($userId !== null && $userId !== '' && is_numeric($userId)) {
            $qb->andWhere('u.uidCreate = :user')
                ->setParameter('user', (int) $userId);
        }
    }

    public function createDataTablesQueryBuilder(
        QueryBuilder $qb,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?string $state = null,
        ?string $userId = null,
        string $scope = 'all'
    ): void {
        $qb->select('u')->from(Audit::class, 'u');
        $this->applyHistoryFilters($qb, $from, $to, $state, $userId, $scope);
    }

    public function countForReport(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?string $state = null,
        ?string $userId = null,
        string $scope = 'all'
    ): int {
        $qb = $this->createQueryBuilder('u')->select('COUNT(u.id)');
        $this->applyHistoryFilters($qb, $from, $to, $state, $userId, $scope);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<Audit>
     */
    public function findForReport(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?string $state = null,
        ?string $userId = null,
        string $scope = 'all'
    ): array {
        $qb = $this->createQueryBuilder('u')->select('u')->orderBy('u.id', 'DESC');
        $this->applyHistoryFilters($qb, $from, $to, $state, $userId, $scope);

        return $qb->getQuery()->getResult();
    }

    /**
     * Conteos agrupados por origen (all, internal, external, system) para el Segmented Control.
     *
     * @return array{all: int, internal: int, external: int, system: int}
     */
    public function getScopeCountsByPeriod(?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null): array
    {
        $counts = [
            'all' => 0,
            'internal' => 0,
            'external' => 0,
            'system' => 0,
        ];

        $qb = $this->createQueryBuilder('u')
            ->select(
                'u.uidCreate AS uid',
                'IDENTITY(usr.internalProfile) AS intId',
                'IDENTITY(usr.externalProfile) AS extId',
                'COUNT(u.id) AS total'
            )
            ->leftJoin(User::class, 'usr', Join::WITH, 'usr.id = u.uidCreate')
            ->where('u.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->groupBy('u.uidCreate', 'usr.internalProfile', 'usr.externalProfile');

        if ($from !== null && $to !== null) {
            $qb->andWhere('u.created BETWEEN :from AND :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        foreach ($qb->getQuery()->getResult() as $row) {
            $qty = (int) $row['total'];
            $counts['all'] += $qty;

            if ((int) $row['uid'] === -1) {
                $counts['system'] += $qty;
            } elseif ($row['extId'] !== null) {
                $counts['external'] += $qty;
            } elseif ($row['intId'] !== null) {
                $counts['internal'] += $qty;
            }
        }

        return $counts;
    }

    /**
     * @deprecated Usar findForReport() con $scope y fechas opcionales.
     */
    public function getActivesforTableByDateOnly(\DateTime $from, \DateTime $to, $userId = null): array
    {
        return $this->findForReport($from, $to, 'all', $userId !== null ? (string) $userId : null);
    }

    /**
     * @deprecated Usar findForReport() con $scope y fechas opcionales.
     */
    public function getActivesforTableByState($state, \DateTime $from, \DateTime $to, $userId = null): array
    {
        return $this->findForReport($from, $to, (string) $state, $userId !== null ? (string) $userId : null);
    }

    public function createDataTablesDateOnlyQueryBuilder(QueryBuilder $qb, ?\DateTimeInterface $from, ?\DateTimeInterface $to, $userId = null): void
    {
        $this->createDataTablesQueryBuilder($qb, $from, $to, 'all', $userId !== null ? (string) $userId : null);
    }

    public function createDataTablesStateQueryBuilder(QueryBuilder $qb, $state, ?\DateTimeInterface $from, ?\DateTimeInterface $to, $userId = null): void
    {
        $this->createDataTablesQueryBuilder($qb, $from, $to, (string) $state, $userId !== null ? (string) $userId : null);
    }
}
