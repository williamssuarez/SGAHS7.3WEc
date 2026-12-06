<?php

namespace App\Repository;

use App\Entity\Emergencia;
use App\Entity\StatusRecord;
use App\Enum\EmergenciasCondicionAlta;
use App\Enum\EmergenciasEstados;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Emergencia>
 */
class EmergenciaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Emergencia::class);
    }

    public function getEmergencyByPatient4Check($patientId)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.paciente = :paciente')
            ->andWhere('u.estado NOT IN (:states)')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('paciente', $patientId)
            ->setParameter('states', [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION])
        ;

        return $query->getQuery()->getOneOrNullResult();
    }

    public function getActivesforTableByDateOnly(\DateTime $from, \DateTime $to)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')

            ->where('u.status = :sts')
            ->andWhere('u.fechaIngreso between :from AND :to')
            ->andWhere('u.estado = :estado')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setParameter('estado', EmergenciasEstados::DISCHARGED)
        ;

        return $query->getQuery()->getResult();
    }

    public function getActivesforTableByState($state, \DateTime $from, \DateTime $to)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u,a')

            ->innerJoin('u.altaMedica', 'a')

            ->where('u.status = :sts')
            ->andWhere('u.estado = :estado')
            ->andWhere('a.condicionAlta = :state')
            ->andWhere('u.fechaIngreso between :from AND :to')

            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('estado', EmergenciasEstados::DISCHARGED)
            ->setParameter('state', $state)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
        ;

        return $query->getQuery()->getResult();
    }

    public function createDataTablesDateOnlyQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, ?\DateTime $from = null, ?\DateTime $to = null)
    {
        $qb->select('u')
           ->from(\App\Entity\Emergencia::class, 'u')
           ->where('u.status = :sts')
           ->andWhere('u.estado IN (:estados)')
           ->setParameter('sts', $this->getEntityManager()->getRepository(\App\Entity\StatusRecord::class)->getActive())
           ->setParameter('estados', [EmergenciasEstados::DISCHARGED, EmergenciasEstados::DERIVED_CONSULTATION]);

        if ($from !== null && $to !== null) {
            $qb->andWhere('u.fechaIngreso between :from AND :to')
               ->setParameter('from', $from)
               ->setParameter('to', $to);
        }
    }

    public function createDataTablesStateQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, $state, ?\DateTime $from = null, ?\DateTime $to = null)
    {
        $qb->select('u')
           ->from(\App\Entity\Emergencia::class, 'u')
           ->where('u.status = :sts')
           ->setParameter('sts', $this->getEntityManager()->getRepository(\App\Entity\StatusRecord::class)->getActive());

        if ($from !== null && $to !== null) {
            $qb->andWhere('u.fechaIngreso between :from AND :to')
               ->setParameter('from', $from)
               ->setParameter('to', $to);
        }

        if ($state === EmergenciasEstados::DERIVED_CONSULTATION->value) {
            $qb->andWhere('u.estado = :estado')
               ->setParameter('estado', EmergenciasEstados::DERIVED_CONSULTATION);
            return;
        }

        $qb->innerJoin('u.altaMedica', 'a')
           ->andWhere('u.estado = :estado')
           ->andWhere('a.condicionAlta = :state')
           ->setParameter('estado', EmergenciasEstados::DISCHARGED)
           ->setParameter('state', $state);
    }

    public function getHistoryCountsByPeriod(?\DateTime $from = null, ?\DateTime $to = null): array
    {
        $counts = [
            'all' => 0,
            EmergenciasCondicionAlta::SENT_HOME->value => 0,
            EmergenciasCondicionAlta::ADMITTED_ROOM->value => 0,
            EmergenciasCondicionAlta::TRANSFER->value => 0,
            EmergenciasCondicionAlta::LEFT->value => 0,
            EmergenciasCondicionAlta::DECEASED->value => 0,
            EmergenciasEstados::DERIVED_CONSULTATION->value => 0,
        ];

        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $qbDischarged = $this->createQueryBuilder('u')
            ->select('a.condicionAlta AS cond, COUNT(u.id) AS total')
            ->innerJoin('u.altaMedica', 'a')
            ->where('u.status = :sts')
            ->andWhere('u.estado = :estado')
            ->groupBy('a.condicionAlta')
            ->setParameter('sts', $activeStatus)
            ->setParameter('estado', EmergenciasEstados::DISCHARGED);

        if ($from !== null && $to !== null) {
            $qbDischarged->andWhere('u.fechaIngreso BETWEEN :from AND :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        foreach ($qbDischarged->getQuery()->getResult() as $row) {
            $cond = $row['cond'];
            $key = $cond instanceof EmergenciasCondicionAlta ? $cond->value : (string) $cond;
            $qty = (int) $row['total'];
            if (array_key_exists($key, $counts)) {
                $counts[$key] = $qty;
            }
            $counts['all'] += $qty;
        }

        $qbDerived = $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->where('u.status = :sts')
            ->andWhere('u.estado = :estado')
            ->setParameter('sts', $activeStatus)
            ->setParameter('estado', EmergenciasEstados::DERIVED_CONSULTATION);

        if ($from !== null && $to !== null) {
            $qbDerived->andWhere('u.fechaIngreso BETWEEN :from AND :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        $derivedCount = (int) $qbDerived->getQuery()->getSingleScalarResult();
        $counts[EmergenciasEstados::DERIVED_CONSULTATION->value] = $derivedCount;
        $counts['all'] += $derivedCount;

        return $counts;
    }
}
