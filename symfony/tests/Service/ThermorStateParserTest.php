<?php

namespace App\Tests\Service;

use App\Service\ThermorStateParser;
use PHPUnit\Framework\TestCase;

final class ThermorStateParserTest extends TestCase
{
    public function testExtractsWaterHeaterValues(): void
    {
        $setup = [
            'devices' => [
                [
                    'controllableName' => 'modbuslink:AtlanticDomesticHotWaterProductionMBLComponent',
                    'states' => [
                        ['name' => 'core:HeatingStatusState', 'value' => 'on'],
                        ['name' => 'modbuslink:MiddleWaterTemperatureState', 'value' => '48.5'],
                        ['name' => 'core:RemainingHotWaterState', 'value' => '120'],
                        ['name' => 'modbuslink:DHWAbsenceModeState', 'value' => 'off'],
                        ['name' => 'core:TargetDHWTemperatureState', 'value' => '55'],
                        ['name' => 'core:BottomTankWaterTemperatureState', 'value' => '32.5'],
                    ],
                ],
                [
                    'controllableName' => 'modbuslink:DHWCumulatedElectricalEnergyConsumptionMBLSystemDeviceSensor',
                    'states' => [
                        ['name' => 'core:ElectricEnergyConsumptionState', 'value' => '345'],
                    ],
                ],
            ],
        ];

        self::assertSame([
            'heatingState' => true,
            'waterTemperature' => 48.5,
            'V40Capacity' => 120,
            'absenceMode' => 0,
            'electricalConsumption' => 345,
            'targetTemperature' => 55.0,
            'bottomTemperature' => 32.5,
        ], (new ThermorStateParser())->extract($setup));
    }

    public function testOptionalTemperatureStatesDefaultToNull(): void
    {
        $setup = [
            'devices' => [
                [
                    'controllableName' => 'modbuslink:AtlanticDomesticHotWaterProductionMBLComponent',
                    'states' => [
                        ['name' => 'core:HeatingStatusState', 'value' => 'off'],
                        ['name' => 'modbuslink:MiddleWaterTemperatureState', 'value' => '38.5'],
                        ['name' => 'core:RemainingHotWaterState', 'value' => '0'],
                        ['name' => 'modbuslink:DHWAbsenceModeState', 'value' => 'on'],
                    ],
                ],
                [
                    'controllableName' => 'modbuslink:DHWCumulatedElectricalEnergyConsumptionMBLSystemDeviceSensor',
                    'states' => [
                        ['name' => 'core:ElectricEnergyConsumptionState', 'value' => '123'],
                    ],
                ],
            ],
        ];

        $result = (new ThermorStateParser())->extract($setup);

        self::assertIsArray($result);
        self::assertNull($result['targetTemperature']);
        self::assertNull($result['bottomTemperature']);
    }

    public function testReturnsNullWhenRequiredStatesAreMissing(): void
    {
        $setup = [
            'devices' => [
                [
                    'controllableName' => 'modbuslink:AtlanticDomesticHotWaterProductionMBLComponent',
                    'states' => [
                        ['name' => 'core:RemainingHotWaterState', 'value' => '120'],
                        ['name' => 'modbuslink:DHWAbsenceModeState', 'value' => 'off'],
                    ],
                ],
                [
                    'controllableName' => 'modbuslink:DHWCumulatedElectricalEnergyConsumptionMBLSystemDeviceSensor',
                    'states' => [],
                ],
            ],
        ];

        self::assertNull((new ThermorStateParser())->extract($setup));
    }
}
