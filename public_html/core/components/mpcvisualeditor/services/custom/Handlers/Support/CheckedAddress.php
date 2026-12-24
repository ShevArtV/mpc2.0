<?php

namespace MpcVEServices\Handlers\Support;

/** Адрес, прошедший проверку: чистый, с известной целью и подтверждённым правом. */
class CheckedAddress
{
    public array $address;
    public WriteTarget $target;

    public function __construct(array $address, WriteTarget $target)
    {
        $this->address = $address;
        $this->target = $target;
    }

    /**
     * Адрес для журнала: уровень — фактический, а не запрошенный. Откат должен попасть
     * туда же, куда ушла правка, даже если секция на странице появится позже.
     */
    public function forJournal(): array
    {
        $address = $this->address;
        unset($address['inherit']);
        if (isset($address['level'])) {
            $address['level'] = $this->target->level;
        }
        return $address + ['target' => $this->target->resourceId];
    }
}
