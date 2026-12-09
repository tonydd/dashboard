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
    case ChatProUsage = 'chat_pro_usage';
    case ChatPriorityEngines = 'chat_priority_engines';
    case ChatReplyLength = 'chat_reply_length';
    case ChatReplyLengthProfiles = 'chat_reply_length_profiles';
    case ChatShoppingLevels = 'chat_shopping_levels';
    case ChatLlmProfiles = 'chat_llm_profiles';
    case ChatReplyTokensRolling = 'chat_reply_tokens_rolling';
    case ChatThroughputStats = 'chat_throughput_stats';
    case ChatStageTimings = 'chat_stage_timings';
    case OfficeAiBackend = 'office_ai_backend';
    case SolarForecast = 'solar_forecast';
    case CameraMotion = 'camera_motion';
    case CameraEventPrune = 'camera_event_prune';
}
