<?php

namespace App\Repository;

use App\Entity\Cirugia;
use App\Entity\Quirofano;
use App\Entity\StatusRecord;
use App\Enum\CirugiaEstados;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Cirugia>
 */
class CirugiaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Cirugia::class);
    }

    public function findDailySchedule(\DateTimeInterface $targetDate): array
    {
        $from = (clone $targetDate)->setTime(0, 0, 0);
        $to = (clone $targetDate)->setTime(23, 59, 59);
        $tz = $targetDate->getTimezone() ?: new \DateTimeZone('America/Caracas');
        $isToday = $targetDate->format('Y-m-d') === (new \DateTime('today', $tz))->format('Y-m-d');

        $activeStates = [
            CirugiaEstados::EN_SALA,
            CirugiaEstados::PRE_OP,
            CirugiaEstados::TRANS_OP,
            CirugiaEstados::POST_OP,
        ];

        $qb = $this->createQueryBuilder('c')
            ->select('c', 'p', 'q', 'm', 'a', 'po')
            ->leftJoin('c.paciente', 'p')
            ->leftJoin('c.quirofano', 'q')
            ->leftJoin('c.cirujanoPrincipal', 'm')
            ->leftJoin('c.anestesiologo', 'a')
            ->leftJoin('c.protocoloOperatorio', 'po')
            ->where('c.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('c.fechaHoraProgramada', 'ASC');

        if ($isToday) {
            $qb->andWhere('(c.fechaHoraProgramada BETWEEN :from AND :to) OR (c.fechaHoraProgramada < :from AND c.estado IN (:activeStates))')
               ->setParameter('activeStates', $activeStates);
        } else {
            $qb->andWhere('c.fechaHoraProgramada BETWEEN :from AND :to');
        }

        return $qb->getQuery()->getResult();
    }

    public function findActiveSurgeryInQuirofano(Quirofano $room, ?int $excludeCirugiaId = null): ?Cirugia
    {
        $activeStates = [
            CirugiaEstados::EN_SALA,
            CirugiaEstados::PRE_OP,
            CirugiaEstados::TRANS_OP,
            CirugiaEstados::POST_OP,
        ];

        $qb = $this->createQueryBuilder('c')
            ->select('c', 'p')
            ->leftJoin('c.paciente', 'p')
            ->where('c.quirofano = :room')
            ->andWhere('c.estado IN (:activeStates)')
            ->andWhere('c.status = :sts')
            ->setParameter('room', $room)
            ->setParameter('activeStates', $activeStates)
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());

        if ($excludeCirugiaId !== null) {
            $qb->andWhere('c.id != :currentId')
               ->setParameter('currentId', $excludeCirugiaId);
        }

        return $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();
    }

    public function getHistoricalCirugiasByDate(\DateTime $start, \DateTime $end, \App\Entity\StatusRecord $status, ?\App\Enum\CirugiaEstados $estado = null): array
    {
        $qb = $this->createQueryBuilder('c')
            ->select('c', 'p', 'q', 'm') // Eager load
            ->join('c.paciente', 'p')
            ->leftJoin('c.quirofano', 'q')
            ->leftJoin('c.cirujanoPrincipal', 'm')
            ->where('c.status = :sts')
            ->andWhere('c.fechaHoraProgramada >= :start')
            ->andWhere('c.fechaHoraProgramada <= :end')
            ->setParameter('sts', $status)
            ->setParameter('start', $start->format('Y-m-d 00:00:00'))
            ->setParameter('end', $end->format('Y-m-d 23:59:59'))
            ->orderBy('c.fechaHoraProgramada', 'DESC');

        if ($estado !== null) {
            $qb->andWhere('c.estado = :estado')
               ->setParameter('estado', $estado);
        }

        return $qb->getQuery()->getResult();
    }

    public function createDataTablesQueryBuilder(
        \Doctrine\ORM\QueryBuilder $qb,
        ?\DateTimeInterface $start,
        ?\DateTimeInterface $end,
        ?CirugiaEstados $estado = null
    ): void {
        $qb->select('c')
            ->from(Cirugia::class, 'c')
            ->where('c.status = :sts')
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive());

        if ($start !== null && $end !== null) {
            $qb->andWhere('c.fechaHoraProgramada >= :start')
                ->andWhere('c.fechaHoraProgramada <= :end')
                ->setParameter('start', $start->format('Y-m-d 00:00:00'))
                ->setParameter('end', $end->format('Y-m-d 23:59:59'));
        }

        if ($estado !== null) {
            $qb->andWhere('c.estado = :estado')
                ->setParameter('estado', $estado);
        }
    }

    /**
     * Conteo agregado por estado quirúrgico para KPIs y segmented bar en el período.
     */
    public function getHistoryCountsByPeriod(?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null): array
    {
        $counts = [
            'all' => 0,
            'en_quirofano' => 0,
            'cerradas' => 0,
        ];
        foreach (CirugiaEstados::cases() as $case) {
            $counts[$case->value] = 0;
        }

        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $qb = $this->createQueryBuilder('c')
            ->select('c.estado AS estado, COUNT(c.id) AS total')
            ->where('c.status = :sts')
            ->groupBy('c.estado')
            ->setParameter('sts', $activeStatus);

        if ($from !== null && $to !== null) {
            $qb->andWhere('c.fechaHoraProgramada >= :from')
                ->andWhere('c.fechaHoraProgramada <= :to')
                ->setParameter('from', $from->format('Y-m-d 00:00:00'))
                ->setParameter('to', $to->format('Y-m-d 23:59:59'));
        }

        $activeKeys = [
            CirugiaEstados::EN_SALA->value,
            CirugiaEstados::PRE_OP->value,
            CirugiaEstados::TRANS_OP->value,
            CirugiaEstados::POST_OP->value,
        ];
        $closedKeys = [
            CirugiaEstados::FINALIZADA->value,
            CirugiaEstados::CANCELADA->value,
        ];

        foreach ($qb->getQuery()->getResult() as $row) {
            $estado = $row['estado'];
            $key = $estado instanceof CirugiaEstados ? $estado->value : (string) $estado;
            $qty = (int) $row['total'];
            if (array_key_exists($key, $counts)) {
                $counts[$key] = $qty;
            }
            if (in_array($key, $activeKeys, true)) {
                $counts['en_quirofano'] += $qty;
            } elseif (in_array($key, $closedKeys, true)) {
                $counts['cerradas'] += $qty;
            }
            $counts['all'] += $qty;
        }

        return $counts;
    }
}

