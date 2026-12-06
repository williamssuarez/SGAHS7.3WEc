<?php

namespace App\Repository;

use App\Entity\Hospitalizaciones;
use App\Entity\StatusRecord;
use App\Enum\HospitalizacionEstados;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Hospitalizaciones>
 */
class HospitalizacionesRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Hospitalizaciones::class);
    }

    public function getActivesforTableByState($state)
    {
        $qb = $this->createQueryBuilder('u');

        $query = $qb
            ->select('u')
            ->where('u.status = :sts')
            ->andWhere('u.estado = :state')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('state', $state);

        return $query->getQuery()->getResult();
    }

    /**
     * Finds all patients currently admitted to a physical bed.
     * Eagerly loads the bed, room, area, patient, and assigned doctor profile to prevent N+1 queries.
     */
    public function findActiveCensus(): array
    {
        return $this->createQueryBuilder('h')
            ->select('h', 'c', 'hab', 'a', 'p', 'med', 'mp')
            ->join('h.camaActual', 'c')
            ->join('c.habitacion', 'hab')
            ->join('hab.area', 'a')
            ->join('h.paciente', 'p')
            ->leftJoin('h.medicoTratante', 'med')
            ->leftJoin('med.internalProfile', 'mp')
            ->where('h.estado = :state')
            ->andWhere('h.status = :sts')
            ->setParameter('state', HospitalizacionEstados::ADMITTED->value)
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->orderBy('a.nombre', 'ASC')
            ->addOrderBy('hab.nombre', 'ASC')
            ->addOrderBy('c.codigo', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function getActivesforTableByDateOnly(\DateTime $startDate, \DateTime $endDate)
    {
        return $this->createQueryBuilder('h')
            ->where('h.status = :sts')
            ->andWhere('h.fechaIngreso >= :start')
            ->andWhere('h.fechaIngreso <= :end')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->orderBy('h.fechaIngreso', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function getActivesforTableByStateAndDate($state, \DateTime $startDate, \DateTime $endDate)
    {
        return $this->createQueryBuilder('h')
            ->where('h.status = :sts')
            ->andWhere('h.estado = :state')
            ->andWhere('h.fechaIngreso >= :start')
            ->andWhere('h.fechaIngreso <= :end')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('state', $state)
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->orderBy('h.fechaIngreso', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function createDataTablesDateOnlyQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, ?\DateTime $startDate = null, ?\DateTime $endDate = null)
    {
        $qb->select('h')
            ->from(Hospitalizaciones::class, 'h')
            ->where('h.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());

        if ($startDate !== null && $endDate !== null) {
            $qb->andWhere('h.fechaIngreso >= :start')
                ->andWhere('h.fechaIngreso <= :end')
                ->setParameter('start', $startDate)
                ->setParameter('end', $endDate);
        }
    }

    public function createDataTablesStateQueryBuilder(\Doctrine\ORM\QueryBuilder $qb, $state, ?\DateTime $startDate = null, ?\DateTime $endDate = null)
    {
        $qb->select('h')
            ->from(Hospitalizaciones::class, 'h')
            ->where('h.status = :sts')
            ->andWhere('h.estado = :state')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('state', $state);

        if ($startDate !== null && $endDate !== null) {
            $qb->andWhere('h.fechaIngreso >= :start')
                ->andWhere('h.fechaIngreso <= :end')
                ->setParameter('start', $startDate)
                ->setParameter('end', $endDate);
        }
    }

    public function getHistoryCountsByPeriod(?\DateTime $from = null, ?\DateTime $to = null): array
    {
        $counts = [
            'all' => 0,
            HospitalizacionEstados::PENDING_BED->value => 0,
            HospitalizacionEstados::ADMITTED->value => 0,
            HospitalizacionEstados::DISCHARGED->value => 0,
        ];

        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $qb = $this->createQueryBuilder('h')
            ->select('h.estado AS estado, COUNT(h.id) AS total')
            ->where('h.status = :sts')
            ->groupBy('h.estado')
            ->setParameter('sts', $activeStatus);

        if ($from !== null && $to !== null) {
            $qb->andWhere('h.fechaIngreso >= :from')
                ->andWhere('h.fechaIngreso <= :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        foreach ($qb->getQuery()->getResult() as $row) {
            $estado = $row['estado'];
            $key = $estado instanceof HospitalizacionEstados ? $estado->value : (string) $estado;
            $qty = (int) $row['total'];
            if (array_key_exists($key, $counts)) {
                $counts[$key] = $qty;
            }
            $counts['all'] += $qty;
        }

        return $counts;
    }
}
