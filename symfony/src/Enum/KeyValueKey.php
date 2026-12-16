<?php

namespace App\Enum;

enum KeyValueKey: string
{
    case Fuel = 'fuel';
    case WasteCollections = 'waste_collections';
    case TrainDepartures = 'train_departures';
    case Solar = 'solar';
    case Home = 'home';
    case Heating = 'heating';
    case Thermor = 'thermor';
    case ThermorSchedule = 'thermor_schedule';
    case ThermorScheduleState = 'thermor_schedule_state';
    case ThermorScheduleRetry = 'thermor_schedule_retry';
    case ThermorApiRateLimit = 'thermor_api_rate_limit';

    case WaterQuality = 'water_quality';
    case Weather = 'weather';
    case Background = 'day_image';
    case DashboardSlideshowReturnSeconds = 'dashboard_slideshow_return_seconds';
    case DashboardSlideshowDurationSeconds = 'dashboard_slideshow_duration_seconds';
    case SlideshowImage = 'slideshow_image';
    case TabletBackground = 'tablet_background';
    case MessengerHeartbeat = 'messenger_heartbeat';
    case TrustedDevices = 'trusted_devices';
    case AirQuality = 'air_quality';
    case OfficeAiBackend = 'office_ai_backend';
    case SolarForecast = 'solar_forecast';
    case SolarForecastAdvice = 'solar_forecast_advice';
    case CameraMotion = 'camera_motion';
    // Plus écrite depuis que la purge caméra ne passe plus par une garde
    // horaire, mais conservée : les bases existantes portent encore cette clé,
    // et Doctrine refuse d'hydrater une valeur absente de l'énumération.
    case CameraEventPrune = 'camera_event_prune';
}
