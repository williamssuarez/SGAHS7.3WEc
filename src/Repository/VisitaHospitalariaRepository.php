<?php

namespace App\Repository;

use App\Entity\StatusRecord;
use App\Entity\VisitaHospitalaria;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VisitaHospitalaria>
 */
class VisitaHospitalariaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VisitaHospitalaria::class);
    }

    /**
     * @return VisitaHospitalaria[]
     */
    public function findActiveVisitsWithRelations(): array
    {
        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        return $this->createQueryBuilder('v')
            ->select('v', 'h', 'p', 'c', 'hab', 'a')
            ->join('v.hospitalizacion', 'h')
            ->join('h.paciente', 'p')
            ->leftJoin('h.camaActual', 'c')
            ->leftJoin('c.habitacion', 'hab')
            ->leftJoin('hab.area', 'a')
            ->where('v.status = :sts')
            ->andWhere('v.estado = :estado')
            ->setParameter('sts', $activeStatus)
            ->setParameter('estado', 'ACTIVA')
            ->orderBy('v.fechaHoraEntrada', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countTodayVisits(): int
    {
        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();
        $todayStart = (new \DateTimeImmutable('now'))->setTime(0, 0, 0);
        $todayEnd = (new \DateTimeImmutable('now'))->setTime(23, 59, 59);

        return (int) $this->createQueryBuilder('v')
            ->select('COUNT(v.id)')
            ->where('v.status = :sts')
            ->andWhere('v.fechaHoraEntrada >= :start')
            ->andWhere('v.fechaHoraEntrada <= :end')
            ->setParameter('sts', $activeStatus)
            ->setParameter('start', $todayStart)
            ->setParameter('end', $todayEnd)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getHistoricalVisitsByDate(\DateTime $start, \DateTime $end, StatusRecord $status): array
    {
        return $this->createQueryBuilder('v')
            ->select('v', 'h', 'p', 'c', 'hab', 'a')
            ->join('v.hospitalizacion', 'h')
            ->join('h.paciente', 'p')
            ->leftJoin('h.camaActual', 'c')
            ->leftJoin('c.habitacion', 'hab')
            ->leftJoin('hab.area', 'a')
            ->where('v.status = :sts')
            ->andWhere('v.estado = :estado')
            ->andWhere('v.fechaHoraEntrada >= :start')
            ->andWhere('v.fechaHoraEntrada <= :end')
            ->setParameter('sts', $status)
            ->setParameter('estado', 'FINALIZADA')
            ->setParameter('start', $start->format('Y-m-d 00:00:00'))
            ->setParameter('end', $end->format('Y-m-d 23:59:59'))
            ->orderBy('v.fechaHoraEntrada', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function createDataTablesQueryBuilder(
        QueryBuilder $qb,
        ?\DateTime $start = null,
        ?\DateTime $end = null,
        string $state = 'all'
    ): void {
        $qb->select('v')
            ->from(VisitaHospitalaria::class, 'v')
            ->where('v.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());

        if ($state !== 'all') {
            $qb->andWhere('v.estado = :estado')
                ->setParameter('estado', $state);
        }

        if ($start !== null && $end !== null) {
            $qb->andWhere('v.fechaHoraEntrada >= :start')
                ->andWhere('v.fechaHoraEntrada <= :end')
                ->setParameter('start', $start)
                ->setParameter('end', $end);
        }
    }

    public function getHistoryCountsByPeriod(?\DateTime $from = null, ?\DateTime $to = null): array
    {
        $counts = [
            'all' => 0,
            'ACTIVA' => 0,
            'FINALIZADA' => 0,
        ];

        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $qb = $this->createQueryBuilder('v')
            ->select('v.estado AS estado, COUNT(v.id) AS total')
            ->where('v.status = :sts')
            ->groupBy('v.estado')
            ->setParameter('sts', $activeStatus);

        if ($from !== null && $to !== null) {
            $qb->andWhere('v.fechaHoraEntrada >= :from')
                ->andWhere('v.fechaHoraEntrada <= :to')
                ->setParameter('from', $from)
                ->setParameter('to', $to);
        }

        foreach ($qb->getQuery()->getResult() as $row) {
            $key = (string) $row['estado'];
            $qty = (int) $row['total'];
            if (array_key_exists($key, $counts)) {
                $counts[$key] = $qty;
            }
            $counts['all'] += $qty;
        }

        return $counts;
    }
}
