<?php

namespace App\Entity\Traits;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

trait CoreVitalesTrait
{
    #[ORM\Column(nullable: true)] // Made nullable for fast ER entry
    #[Assert\Range(notInRangeMessage: "Temperatura fuera de rango fisiológico (34°C - 42°C)", min: 34, max: 42)]
    #[Gedmo\Versioned]
    private ?float $temperatura = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(notInRangeMessage: "Presion sistolica no es fisicamente posible (70 - 250).", min: 70, max: 250)]
    #[Gedmo\Versioned]
    private ?int $paSistolica = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(notInRangeMessage: "Presion diastolica no es fisicamente posible (40 - 150).", min: 40, max: 150)]
    #[Gedmo\Versioned]
    private ?int $paDiastolica = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(notInRangeMessage: "Frecuencia cardíaca no plausible (30 - 250 lpm)", min: 30, max: 250)]
    #[Gedmo\Versioned]
    private ?int $frecuenciaCardiaca = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(notInRangeMessage: "Frecuencia respiratoria no plausible (8 - 80 rpm)", min: 8, max: 80)]
    #[Gedmo\Versioned]
    private ?int $frecuenciaRespiratoria = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(notInRangeMessage: "El SpO2 debe estar entre 50% y 100%", min: 50, max: 100)]
    #[Gedmo\Versioned]
    private ?float $spo2 = null;

    public function getTemperatura(): ?float
    {
        return $this->temperatura;
    }

    public function setTemperatura(float $temperatura): static
    {
        $this->temperatura = $temperatura;

        return $this;
    }

    public function getPaSistolica(): ?int
    {
        return $this->paSistolica;
    }

    public function setPaSistolica(int $paSistolica): static
    {
        $this->paSistolica = $paSistolica;

        return $this;
    }

    public function getPaDiastolica(): ?int
    {
        return $this->paDiastolica;
    }

    public function setPaDiastolica(int $paDiastolica): static
    {
        $this->paDiastolica = $paDiastolica;

        return $this;
    }

    public function getFrecuenciaCardiaca(): ?int
    {
        return $this->frecuenciaCardiaca;
    }

    public function setFrecuenciaCardiaca(int $frecuenciaCardiaca): static
    {
        $this->frecuenciaCardiaca = $frecuenciaCardiaca;

        return $this;
    }

    public function getFrecuenciaRespiratoria(): ?int
    {
        return $this->frecuenciaRespiratoria;
    }

    public function setFrecuenciaRespiratoria(int $frecuenciaRespiratoria): static
    {
        $this->frecuenciaRespiratoria = $frecuenciaRespiratoria;

        return $this;
    }

    public function getSpo2(): ?float
    {
        return $this->spo2;
    }

    public function setSpo2(float $spo2): static
    {
        $this->spo2 = $spo2;

        return $this;
    }

    #[Assert\Callback]
    public function validateBloodPressure(ExecutionContextInterface $context, $payload): void
    {
        if ($this->paSistolica !== null && $this->paDiastolica !== null) {
            if ($this->paDiastolica >= $this->paSistolica) {
                $context->buildViolation('Presion diastolica no puede ser mas alta o igual a la presion sistolica.')
                    ->atPath('paDiastolica')
                    ->addViolation();
            }
        }
    }

    public function getStatusColor(string $type): string
    {
        return match($type) {
            'temp' => ($this->temperatura !== null && ($this->temperatura >= 38.0 || $this->temperatura < 36.0)) ? 'text-danger' : '',
            'presi' => (($this->paSistolica !== null && $this->paSistolica >= 140) || ($this->paDiastolica !== null && $this->paDiastolica >= 90)) ? 'text-danger' : '',
            'fc'   => ($this->frecuenciaCardiaca !== null && ($this->frecuenciaCardiaca > 100 || $this->frecuenciaCardiaca < 60)) ? 'text-warning' : '',
            'fr'   => ($this->frecuenciaRespiratoria !== null && ($this->frecuenciaRespiratoria > 20 || $this->frecuenciaRespiratoria < 12)) ? 'text-warning' : '',
            'spo2' => ($this->spo2 !== null && $this->spo2 < 94) ? 'text-danger' : '',
            default => '',
        };
    }
}
