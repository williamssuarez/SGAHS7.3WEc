<?php

namespace App\Repository;

use App\Entity\Area;
use App\Entity\HorarioVisitas;
use App\Entity\StatusRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HorarioVisitas>
 */
class HorarioVisitasRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HorarioVisitas::class);
    }

    /**
     * Checks if a given area is open for visits at the provided time.
     */
    public function isAreaOpenForVisits(Area $area, \DateTimeInterface $currentTime): bool
    {
        $currentDay = (int) $currentTime->format('N');
        $timeString = $currentTime->format('H:i:s');

        $result = $this->createQueryBuilder('h')
            ->select('count(h.id)')
            ->where('h.area = :area')
            ->andWhere('h.diaSemana = :day')
            ->andWhere('h.horaInicio <= :time')
            ->andWhere('h.horaFin >= :time')
            ->andWhere('h.status = :sts')
            ->setParameter('area', $area)
            ->setParameter('day', $currentDay)
            ->setParameter('time', $timeString)
            ->setParameter('sts', $this->getEntityManager()->getRepository(StatusRecord::class)->getActive())
            ->getQuery()
            ->getSingleScalarResult();

        return $result > 0;
    }

    /**
     * Returns unique active Areas with an active visiting schedule open right now.
     *
     * @return Area[]
     */
    public function findOpenAreasAt(\DateTimeInterface $currentTime): array
    {
        $currentDay = (int) $currentTime->format('N');
        $timeString = $currentTime->format('H:i:s');
        $activeStatus = $this->getEntityManager()->getRepository(StatusRecord::class)->getActive();

        $horarios = $this->createQueryBuilder('h')
            ->select('h', 'a')
            ->innerJoin('h.area', 'a')
            ->where('h.status = :sts')
            ->andWhere('a.status = :sts')
            ->andWhere('h.diaSemana = :day')
            ->andWhere('h.horaInicio <= :time')
            ->andWhere('h.horaFin >= :time')
            ->setParameter('sts', $activeStatus)
            ->setParameter('day', $currentDay)
            ->setParameter('time', $timeString)
            ->orderBy('a.nombre', 'ASC')
            ->getQuery()
            ->getResult();

        $areas = [];
        foreach ($horarios as $horario) {
            $area = $horario->getArea();
            if ($area !== null) {
                $areas[$area->getId()] = $area;
            }
        }

        return array_values($areas);
    }
}
