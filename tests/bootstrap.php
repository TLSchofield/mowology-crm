<?php
declare(strict_types=1);

// Database timestamps are timezone-less. Keep date arithmetic deterministic across
// developer/CI host timezones and daylight-saving transitions.
date_default_timezone_set('UTC');

// Composer autoloader (PHPUnit + smalot/pdfparser)
require_once __DIR__ . '/../vendor/autoload.php';

// Production-only deps live under public/vendor (mpdf, stripe-php, etc.).
// Pull that autoload in too so service classes that typehint Stripe types can
// be loaded by tests. Loaded conditionally so a missing public/vendor doesn't
// hard-break the suite — tests that don't need Stripe still run.
if (file_exists(__DIR__ . '/../public/vendor/autoload.php')) {
    require_once __DIR__ . '/../public/vendor/autoload.php';
}

// Load service classes under test
// No namespace — plain PHP classes, loaded directly

// Settings — public business registry lookup (no live HTTP in unit tests)
require_once __DIR__ . '/../app/Modules/Settings/Services/Registry/BusinessRegistryProvider.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/Registry/OrgBookBcProvider.php';

// Accounting
require_once __DIR__ . '/../app/Modules/Accounting/Services/LedgerService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/ReportingService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/OwnerFreedomService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/OverheadSuggestionService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PennyRevisitService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/LedgerSyncService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/CapitalItemRule.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/RulesEngine.php';
require_once __DIR__ . '/../app/Modules/Money/Services/MoneyOverviewService.php';
require_once __DIR__ . '/../app/Modules/AppReports/Services/AppReportService.php';
require_once __DIR__ . '/../app/Modules/SnapCases/Services/SnapCaseService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/GstReportService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/TaxEngine.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/AlertEngine.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankImportService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/AccountingService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/InvoiceReconciliationService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/EtransferInboxService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/EtransferClaimAlertService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/YardiEftInboxService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/ClientCreditService.php';
require_once __DIR__ . '/../app/Services/Messaging/EmailWrapper.php';
require_once __DIR__ . '/../app/Services/Messaging/EmailLog.php';
require_once __DIR__ . '/../app/Services/Messaging/EmailDeliveryHealth.php';

// Quotes
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteLineChoiceService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteRecipientService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteCoverService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteCoverDocumentService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteIntakeDetails.php';

// Department heads — shared brain
require_once __DIR__ . '/../app/Services/HeadBrain.php';
require_once __DIR__ . '/../app/Services/BrainPageService.php';
// head_lessons (migration 1348): one learning record for every head; Penny's adapter
require_once __DIR__ . '/../app/Services/HeadLessons.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PennyLessons.php';

// Sales — Sam, the sales head
require_once __DIR__ . '/../app/Modules/Sales/Services/LeadScore.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/ClientRhythm.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/ComparablePricing.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamInvoiceHistory.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamSignals.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/QuoteJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/RouteReconciliationService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/RenewalRadar.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/ClientTier.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/ObjectionReply.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SalesDeskService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamFollowupService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamQuestionService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamBadgeService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamBrainService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SalesInboxService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamRequestService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/QuoteApprovalService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/MaterialDeliveryService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/CashFlowForecastService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/BreakService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VendorPlacementRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VendorLotService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VendorHoursService.php';
// Otto's end-of-day missed-visit review (migration 1349)
require_once __DIR__ . '/../app/Modules/Operations/Services/MissedVisitRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/MissedVisitReviewService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VisitDurationRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VisitWindowRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VisitWindowService.php';
require_once __DIR__ . '/../app/Core/OnboardingQuestions.php';
require_once __DIR__ . '/../app/Core/ApiResponse.php';
require_once __DIR__ . '/../app/Core/Auth/AuthFreshness.php';
require_once __DIR__ . '/../app/Core/Tenant.php';
require_once __DIR__ . '/../app/Core/BusinessCronFanout.php';
require_once __DIR__ . '/../app/Core/CronSchedule.php';
require_once __DIR__ . '/../app/Core/BusinessCrons.php';
require_once __DIR__ . '/../app/Core/CronLock.php';
require_once __DIR__ . '/../app/Core/Auth/JwtService.php';
// One phone sign-in for every business (2026-11-11): token.php's check + token, and the ittai.ca directory
require_once __DIR__ . '/../app/Core/Auth/PhoneSignIn.php';
require_once __DIR__ . '/../app/Modules/Auth/Services/BusinessDirectory.php';
require_once __DIR__ . '/../app/Modules/Team/Services/PasswordChangeRules.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/PortalProfileAudit.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/TextBridgeService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/UnclaimedReplyService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/QuoteViewNotifier.php';

// Offline times from phones (clock in/out)
require_once __DIR__ . '/../app/Modules/Team/Services/OfflineTime.php';
require_once __DIR__ . '/../app/Modules/Team/Services/StartLocationRule.php';
require_once __DIR__ . '/../app/Modules/Team/Services/VisitTimerStopPolicy.php';

// Ada — head of Technology
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaRules.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaDeskService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AppVersionFeed.php';
require_once __DIR__ . '/../app/Modules/Release/Services/WalkRecordValidator.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/DesktopLoginEmail.php';
require_once __DIR__ . '/../app/Modules/Team/Services/HelperGrants.php';
require_once __DIR__ . '/../app/Modules/Team/Services/UserSeatPolicy.php';
require_once __DIR__ . '/../app/Modules/Team/Services/HelperInviteEmail.php';
require_once __DIR__ . '/../app/Modules/Team/Services/HelperInviteService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AuditDiff.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AuditTrail.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaSecurityRules.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaSecurityWatch.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AuditExportService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/SecurityPostureRules.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/SecurityPostureService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaFixedMarks.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaServerErrors.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AppVitalsService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaAppVitals.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/PulseRules.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/PulseService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaRiskRegister.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaAcceptedRisks.php';

// Yui — comms / client relations head
require_once __DIR__ . '/../app/Modules/Comms/Services/InboundIdentityService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiRules.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiAutopayOffer.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiStatementOffer.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiMessageService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiActions.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiDraftService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiDeskService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiAutopayOffer.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/UntrustedAsk.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/ReplyClock.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/UpsetSignal.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/DraftChecks.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiBadgeService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/YuiBrainService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/ClueService.php';
// Tim's iCloud as a read-only source (mailbox config, read-only IMAP helpers, router, leads, vendor mail)
require_once __DIR__ . '/../app/Services/Mail/MailboxConfig.php';
require_once __DIR__ . '/../app/Services/Mail/ImapReader.php';
require_once __DIR__ . '/../app/Services/Mail/ImapClient.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/MailboxPollLock.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/EmailLeadService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/VendorMessageService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptInboxService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptInboxRereadService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptAttachmentGuard.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimesheetWeekService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimesheetReopenService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimesheetOwnerMobileService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimeEntryAdminService.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/IcloudInboxRouter.php';
// Tidy iCloud (the one mailbox WRITER, the filing classifier, the tidy service + its IMAP port)
require_once __DIR__ . '/../app/Services/Mail/ImapWriter.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/MailTidyClassifier.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/MailTidyPort.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/ImapTidyPort.php';
require_once __DIR__ . '/../app/Modules/Comms/Services/MailTidyService.php';
// Consent ledger
require_once __DIR__ . '/../app/Modules/Consent/Services/ConsentLedgerService.php';
require_once __DIR__ . '/../app/Modules/Consent/Services/CaslRules.php';
require_once __DIR__ . '/../app/Modules/Referrals/Services/ReferralRules.php';

// Reviews
require_once __DIR__ . '/../app/Modules/Reviews/Services/ReviewRequestService.php';

// Mia — marketing & relationships head
require_once __DIR__ . '/../app/Modules/Marketing/Services/ArticleGeneratorService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaWording.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaSeasonalHistory.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaThanksService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/TrackingLinks.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaFinder.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaBadgeService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaListingJobs.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaQuestionService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaBrainService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaDeskService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/VoiceProfile.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/EvidenceMinimums.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/ContentMix.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/AdDiagnostics.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MarketingWeek.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaCampaignService.php';
// Mia — channels (GBP, social, website watch, listings) and the media library
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaSeasonThemes.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/ReviewReplyDrafter.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/WebsiteWatchRules.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/WebsiteWatchService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/ListingsService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MediaTagRules.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MediaTagService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MediaPickerService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaSocialService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaThemeOutcomes.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaChannelsService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaCalendar.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/WaterRestrictionService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/SendTimeService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaSequenceService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaEmailHubService.php';

// Otto — operations head
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/ParcelLotService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CityParcelService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoAutoPlaceService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/ClockWeekRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/WeekLoadRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SeasonalStockRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierReviewRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoHarvestService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/HttpFetch.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/ParcelLotService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CityParcelService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoAutoPlaceService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/LeadRouteDay.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoLeadService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OpsDeskService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoActionService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoQuestionService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoBadgeService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoBrainService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/DispatchRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/MunicipalRuleService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/EquipmentService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/EquipmentReceiptIntakeService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/TrainingRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/TrainingService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/PropertyReadinessService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/ParcelLotService.php';      // lot borders from ParcelMap BC (2026-10-18)
require_once __DIR__ . '/../app/Modules/Operations/Services/CityParcelService.php';     // a city's own lot map, by address (2026-10-19)
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoAutoPlaceService.php';  // Otto's own pins + lot borders
require_once __DIR__ . '/../app/Modules/Comms/Services/BuildingManagerService.php';    // Yui: who manages a building
require_once __DIR__ . '/../app/Modules/Comms/Services/InboundQuestionService.php';   // Yui: Who is this?
require_once __DIR__ . '/../app/Modules/Comms/Services/InboundAlertService.php';   // Yui: Who is this?
require_once __DIR__ . '/../app/Modules/Operations/Services/TripSegmentService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptFactsService.php';   // printed receipt facts (1227); StopEvidence uses its parser
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptParserScoreService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptCatalogService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/LineProductLinkService.php';   // catalogue product -> own product (1472)
require_once __DIR__ . '/../app/Modules/Operations/Services/StopEvidenceService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/TripCostService.php';
// Work with nothing scheduled + real visit lengths (migrations 1265 / 1266)
require_once __DIR__ . '/../app/Modules/Operations/Services/UnscheduledWorkRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/UnscheduledWorkService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoContractLogService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VisitDurationRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/VisitDurationService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/PropertyBorderRules.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/PropertyBorderService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoScheduleService.php';
// Shared cost facts (migration 1218): Otto writes, Sam / Penny / Charlie read
require_once __DIR__ . '/../app/Modules/Operations/Services/CostFactsService.php';
// Special requests on arrival (migrations 1295–1299): matcher, service, crew gate
require_once __DIR__ . '/../app/Modules/Operations/Services/SpecialRequestMatcher.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SpecialRequestService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SpecialRequestGate.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/TripAttributionService.php';
// Supplier stops + Otto's job pick for material receipts (migration 1359)
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierStopService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierJobSuggestService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/TripLineSuggester.php';

// Sales — Sam the Closer (rate card + pricing)
require_once __DIR__ . '/../app/Modules/Sales/Services/CloserPricing.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamRequestRules.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/JobberLineParser.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SiteMinutesModel.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/DriveMinutesAdded.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/CloserRateCard.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/MulchPriceBand.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/CloserService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/CloserSettingsService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/MulchPricingService.php';

// Charlie — Chief of Staff
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieRankService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/BriefStatus.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/UrgencyGuard.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/BriefTrend.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieVoice.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieBriefService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/HeadStateService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/PennyBriefAdapter.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/HouseBriefAdapter.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/KanameOpenRule.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/HeadBriefReadyService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/HeadNavService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/KanameWorkspaceService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/KanameBandService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/DailyQuote.php';
require_once __DIR__ . '/../app/Services/Pdf/PdfFormFiller.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/DepositBackfillService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CompanyProfileService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CompanyDocumentService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierDirectoryService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierFormService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierContactService.php';
// Supplier price lists + shared catalogue (migration 1331)
require_once __DIR__ . '/../app/Services/Spreadsheet/XlsxReader.php';
require_once __DIR__ . '/../app/Services/Spreadsheet/SheetReader.php';   // + XlsReader (old .xls)
require_once __DIR__ . '/../app/Services/Spreadsheet/PdfTableReader.php';   // supplier PDF price tables (2026-10-19)
require_once __DIR__ . '/../app/Modules/Operations/Services/PlantNameNormalizer.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CatalogMatchers.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierListParser.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierFormatInferrer.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierWebCatalogReader.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CatalogService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/CatalogTaxonService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierPriceListService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/SupplierSearchService.php';   // best price across supplier lists (2026-10-19)
require_once __DIR__ . '/../app/Modules/Operations/Services/MarketPriceService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/MulchPricingService.php';     // local market prices, shared regional layer (2026-10-19)
require_once __DIR__ . '/../app/Modules/Operations/Services/EquipmentPlateParser.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/EquipmentCatalogService.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/EquipmentImportService.php';
require_once __DIR__ . '/Unit/Operations/PriceListFixtures.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieBadgeService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieDeskService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieBriefEmail.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/DeadlineRules.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/DeadlineService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/AccountantPackService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/ConflictRules.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieInboxService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieUrgentService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieForemanService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/TeamCardService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieFactAnswerer.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieAskService.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieSupplierAnswer.php';
require_once __DIR__ . '/../app/Modules/Search/Services/UniversalSearchService.php';
require_once __DIR__ . '/../app/Modules/Search/Services/ClientFactAnswerer.php';

require_once __DIR__ . '/../app/Modules/Invoices/Services/StatementService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/AutomatedInvoiceInbox.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceReminderRules.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/PayerTone.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/ReminderGate.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceReminderNowService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoicePaymentRecordService.php';

// Products
require_once __DIR__ . '/../app/Modules/Products/Services/ProductQuickAddService.php';
require_once __DIR__ . '/../app/Services/Invoices/InvoiceReader.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/InvoiceLearnService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/FieldRecommendationService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/FieldAskService.php';
// Label photo → product / machine; receipts → products; Otto's care view and manual reading (migration 1225)
require_once __DIR__ . '/../app/Modules/Products/Services/LabelReaderService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/ProductProposalService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/LabelCaptureService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/ProductCareService.php';
require_once __DIR__ . '/../app/Modules/Products/Services/ProductFactAnswerer.php';
require_once __DIR__ . '/../app/Modules/Operations/Services/OttoManualService.php';

// Expenses
require_once __DIR__ . '/../app/Services/Receipts/LineItemFit.php';
require_once __DIR__ . '/../app/Services/Receipts/ReceiptIntakeRules.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptInboxService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptArchiveService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptIntakeService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptBookkeeperRules.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptBookkeeperService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/BookkeeperDeskService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/LineItemBackfillService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyReadService.php';   // Penny's read on the receipt screens (2026-10-13)
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptTrailService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyQuestionService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptPaymentHabits.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/CompanyDetailsService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyBadgeService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyBrainService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennySelfAuditService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/MissingReceiptService.php';   // missing-receipt chaser (1245)
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankRuleLearning.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankDeskService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankLineReceipts.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankGuidanceService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/LedgerAccountMap.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/LedgerRepostService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankReceiptSweep.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/StatementCloseService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/StatementCoverageService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/EtransferDeskService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PaymentClueService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankInvoiceMatchService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/RecurringBillService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankDuplicateCleanup.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/StripePayoutService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankLineMoveService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/IncomeCleanupService.php';
// Payments reconciled against invoices — CRM + Jobber, one matcher (migration 1260)
require_once __DIR__ . '/../app/Modules/Accounting/Services/PaymentMatchService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/CreditCardPayableAuditService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankTransferDirectionRepair.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankAccountSplitService.php';
// Bank balance check + each invoice payment its own journal entry (migration 1236)
require_once __DIR__ . '/../app/Modules/Accounting/Services/InvoicePaymentPlanner.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankBalanceCheckService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/StatementReconcileService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/SettlementStatusService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankLineAge.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PulseBands.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JournalEntryCheck.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/CloseNarrative.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/TaxInstalmentNote.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankLineReceipts.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/MonthCloseService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BooksWatchService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PayerIdentityService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/MonthCloseListService.php';
// Wave payroll import + shareholder account (migration 1255)
require_once __DIR__ . '/../app/Modules/Accounting/Services/PayrollRunChecks.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/WavePayrollImportService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PayrollRemitMatch.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PayrollRemitCheck.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/ShareholderAccountService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/Fy2026OpeningService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JobberCsv.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JobberImportService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JobberLedgerService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JobberPriceHistory.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/JobberQuoteHistory.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/DuplicateReceiptService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyMonthJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/AccountantQuestionService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/BankLineEvidence.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptAmountRules.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptDateCheck.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyReceiptJobAdapter.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpensePulseService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/TwinFinder.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/RepeatAmountFinder.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/TwinCheckService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseApprovalService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/OwnerApprovalDefaultService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/AccountOwner.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptSelfFiling.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ClosedBooks.php';   // the one closed-books resolver (2026-11-27)
require_once __DIR__ . '/../app/Modules/Expenses/Services/ClosedYearReceiptTrace.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseLookupService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseCreateGuard.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseLineItemService.php';
// One gate for every expense change + split a receipt by line (migration 1233)
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseSplitService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseGateHooks.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpenseGate.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ExpensePersonalService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptCatalogService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptReviewService.php';
require_once __DIR__ . '/Unit/Expenses/ExpenseGateTestKit.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptCaptureService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptImageLinks.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/RiskExplainer.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyKnowledgeService.php';

// Sales (Sam) — the reply card the iOS app's sales-head-mobile.php builds
require_once __DIR__ . '/../app/Modules/Sales/Services/SalesDeskService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamFollowupService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamReplyCard.php';
// Line-item learning: parser quality gate, LLM tier validators, ReceiptLearning helpers
require_once __DIR__ . '/../app/Services/Receipts/ReceiptLineItemIntelligence.php';

// Contacts
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactMergeLinks.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ClientActionsService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/OnsiteContactService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactTeamService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactInvoiceService.php';
require_once __DIR__ . '/../app/Modules/Contracts/Services/ContractBillingCompany.php';
require_once __DIR__ . '/../app/Modules/Contracts/Services/ContractBundleService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactTimelineService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/CompanyDeleteGuard.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactDuplicateFinder.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/FirstWeekService.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/TenantBrand.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/FirstWeekMenu.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/FirstWeekFocus.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceInsightsService.php';

// Clients (Client/Account model — Phase 0)
require_once __DIR__ . '/../app/Modules/Clients/Services/BillToResolver.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/ClientPropertySearchIndex.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/ClientDirectorySearch.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/ClientPipelineLoader.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/RecipientDriftReport.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/ContactRosterSync.php';
require_once __DIR__ . '/../app/Modules/Clients/Services/ContactRoster.php';

// Contracts
require_once __DIR__ . '/../app/Modules/Contracts/Services/ContractService.php';
require_once __DIR__ . '/../app/Modules/Contracts/Services/ContractTermsService.php';
require_once __DIR__ . '/../app/Modules/Contracts/Services/SnowContractService.php';
require_once __DIR__ . '/../app/Modules/Contracts/Services/SnowWeeklyStatementService.php';

// Invoices
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceFromVisitService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceLineItems.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/ClientAgreedPrices.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceNoteFormatter.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceSnowTerms.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaInvoiceLibrary.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaInvoiceSuggestion.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceRouting.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/UnbilledWorkFinder.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceCrewTime.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/SitePresence.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceRefundService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceMoveService.php';

// CMS
require_once __DIR__ . '/../app/Modules/CMS/Services/ArticleService.php';
require_once __DIR__ . '/../app/Modules/CMS/Services/CmsHtmlSanitizer.php';
require_once __DIR__ . '/../app/Modules/CMS/Services/CmsThemeFunctions.php';
require_once __DIR__ . '/../app/Modules/CMS/Services/CmsSiteFunctions.php';

// Privacy
require_once __DIR__ . '/../app/Modules/Privacy/Services/PrivacyService.php';

// Agents (policy + ledger + tasks + registries + evals + studio)
require_once __DIR__ . '/../app/Modules/Agents/Services/AgentStudioService.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/HeadProgressService.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/SkillRegistry.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/AgentEvals.php';
require_once __DIR__ . '/../app/Services/Copy/DraftSafety.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/TaskService.php';
require_once __DIR__ . '/../app/Modules/Tasks/Services/TaskCreateService.php';
require_once __DIR__ . '/../app/Modules/Tasks/Services/TaskScheduleService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/UnbilledVisitService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteFromPhoneService.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceFromPhoneService.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/AgentDetectors.php';
require_once __DIR__ . '/../app/Modules/Agents/Services/AgentActivity.php';

// Tenant context
require_once __DIR__ . '/../app/Services/TenantContext.php';

// Invoice reminders / rejection notices
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceReminderRules.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceRejectionNotice.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceRejectionWatch.php';

// Pulse (health monitor)
require_once __DIR__ . '/../app/Modules/Technology/Services/SecurityPostureRules.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/PulseService.php';

// Charlie payment story
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharliePaymentStory.php';
require_once __DIR__ . '/../app/Modules/ChiefOfStaff/Services/CharlieAnswerStyle.php';

// LLM gateway
require_once __DIR__ . '/../app/Services/LlmDailyCap.php';
require_once __DIR__ . '/../app/Services/Llm/ModelCatalog.php';
require_once __DIR__ . '/../app/Services/Llm/LlmFence.php';
require_once __DIR__ . '/../app/Services/Llm/LlmGateway.php';

// Legal (platform Terms of Service)
require_once __DIR__ . '/../app/Modules/Legal/Services/TermsService.php';

// Quiz / Certification
require_once __DIR__ . '/../app/Modules/Quiz/Services/CertificationService.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/VariantQuestionService.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/HydrangeaMasterclassSeeder.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/PreshiftGate.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/MandatoryCourseQuizService.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/PreshiftGate.php';

// Jobs
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitActivityService.php';

// Settings
require_once __DIR__ . '/../app/Modules/Settings/Services/BrandScrapeService.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/InvoiceWording.php';

// Team
require_once __DIR__ . '/../app/Modules/Team/Services/GeofenceService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimesheetService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TimesheetApprovalService.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/CrewViewScope.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/AppointmentService.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/VisitNeedsService.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/ScheduleListService.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/SnowRunGate.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/StatementBooksCheckService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/ReceiptBankCheck.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/VendorDetailsService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteSendService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/SamAcceptanceService.php';
require_once __DIR__ . '/../app/Modules/Quotes/Services/QuoteAcceptService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/HoldingRepostService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/ProximityAutoStartService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TrackingIngestService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TrackingConsentService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TrackingHealthService.php';
require_once __DIR__ . '/../app/Modules/Team/Services/TrackingSetupGate.php';
require_once __DIR__ . '/../app/Modules/Team/Services/DepartureAutoStopService.php';

// Driver (commercial vehicle trip inspections)
require_once __DIR__ . '/../app/Modules/Driver/Services/TripReportService.php';
require_once __DIR__ . '/../app/Modules/Driver/Services/PreTripBypassService.php';

// Tracking (Trackimo truck GPS)
require_once __DIR__ . '/../app/Modules/Tracking/Services/TrackimoService.php';
require_once __DIR__ . '/../app/Modules/Tracking/Services/TruckLocationService.php';

// Push notifications
require_once __DIR__ . '/../app/Services/Push/FcmService.php';
require_once __DIR__ . '/../app/Services/Push/DeviceTokenService.php';

// Jobs (plan/visit engine — Phase 2 extraction; pure recurrence/profit math is unit-tested)
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitGenerationService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/PlanProfitabilityService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/PlanMaterialsService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/WebServiceCatalog.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/PlanHelpersService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitLifecycleService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/ClusterService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitWorkService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitPhotoService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/FieldJobService.php';
require_once __DIR__ . '/../app/Modules/Schedule/Services/ServiceTypeFilter.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/CalendarStopTidyService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitPullForwardService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/ServiceHistoryService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/FieldSearchService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/ClientVisibilityService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/SeasonalOutlookService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/SeasonalOutlookRefreshService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/CrewAssignmentService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitCarryGuard.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/StopRescheduleService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitResizeService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitSummaryService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitEditService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/RecurringScheduleService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/CalendarCreateService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/VisitEndorsementService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/WeatherGuardSummary.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/WeatherActionGuard.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/WeatherSnapshotService.php';
require_once __DIR__ . '/../app/Modules/Portfolio/Services/BeforeAfterService.php';
require_once __DIR__ . '/../app/Modules/Portfolio/Services/BeforeAfterJobAdapter.php';

// Social (Meta/GBP publishing — credential contract + connection health)
require_once __DIR__ . '/../app/Modules/Social/Services/SocialEncryption.php';
require_once __DIR__ . '/../app/Modules/Social/Services/MetaService.php';
require_once __DIR__ . '/../app/Modules/Social/Services/SocialAccountHealth.php';
require_once __DIR__ . '/../app/Modules/Social/Services/SocialConnectionState.php';
require_once __DIR__ . '/../app/Modules/Social/Services/GbpService.php';
require_once __DIR__ . '/../app/Modules/Social/Services/SocialAccountConnectService.php';

// Payments (autopay eligibility — pure rule, re-checked under the invoice lock)
require_once __DIR__ . '/../app/Services/Payments/AutopayEligibility.php';
require_once __DIR__ . '/../app/Services/Payments/StripeErrorRules.php';

// Integration test base class (needed when --testsuite Integration is run)
require_once __DIR__ . '/Integration/ApiTestCase.php';

// The Accountant's Ledger (2026-10-13): fence, GIFI, journal browser, lock exceptions, invite
require_once __DIR__ . '/../app/Core/Auth/RoleRules.php';
require_once __DIR__ . '/../app/Core/Auth/AccountantFence.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/GifiRules.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/GifiService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/JournalBrowserService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/LockExceptionService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/AccountantInviteService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/LedgerExport.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/FiscalYear.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/AccountantExport.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/LedgerSite.php';
// Ledger step 2: comparative TB, GL, QBO journal, XLSX writer
require_once __DIR__ . '/../app/Services/Spreadsheet/XlsxWriter.php';
require_once __DIR__ . '/../app/Services/Spreadsheet/XlsxReader.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/Fy2026OpeningService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/ComparativeTrialBalanceService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/GeneralLedgerService.php';
require_once __DIR__ . '/../app/Modules/Ledger/Services/QboJournalExport.php';
// Pulled from production 2026-10-13 (vendor knowledge commons + SMS templates were live-only)
require_once __DIR__ . '/../app/Modules/Knowledge/Services/VendorIdentity.php';
require_once __DIR__ . '/../app/Modules/Knowledge/Services/CategoryTaxonomy.php';
require_once __DIR__ . '/../app/Modules/Knowledge/Services/LocalVendorKnowledgeStore.php';
require_once __DIR__ . '/../app/Modules/Knowledge/Services/CodeSuggestionGate.php';
require_once __DIR__ . '/../app/Services/Messaging/SmsTemplates.php';
require_once __DIR__ . '/../app/Services/Receipts/ReceiptThumb.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/PaymentOnTheWay.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/WeekStripService.php';
require_once __DIR__ . '/../app/Modules/Jobs/Services/StopCardText.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/BedLocator.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/PlantIdService.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/PlantCareService.php';
require_once __DIR__ . '/../app/Modules/Quiz/Services/SitePlantQuizService.php';
require_once __DIR__ . '/../app/Modules/Technology/Services/AdaServerErrors.php';
// Penny onboarding step 1 (global namespace; production has no autoloader)
require_once __DIR__ . '/../app/Modules/Settings/Services/Registry/BusinessRegistryProvider.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/Registry/OrgBookBcProvider.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/Registry/FakeRegistryProvider.php';
require_once __DIR__ . '/../app/Modules/Settings/Api/BusinessIdentityRequest.php';
require_once __DIR__ . '/../app/Modules/Settings/Services/BusinessIdentityService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboConnectionService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboPhoneCallbackService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboSyncService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboExpenseSyncService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboAutoSetupService.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboClientPayService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/OwnerQuestionService.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/OnboardingService.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/OnboardingApiPresenter.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/OnboardingStepService.php';
require_once __DIR__ . '/../app/Modules/Contacts/Services/ContactImportService.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/SignUpService.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/SignUpCodeEmail.php';
require_once __DIR__ . '/../app/Modules/Onboarding/Services/SignUpRequestThrottle.php';
require_once __DIR__ . '/../app/Modules/QuickBooks/Services/QboOnboardingService.php';
// Penny Payroll (2026-10-21): CRA / BC rules by pay date
require_once __DIR__ . '/../app/Modules/Payroll/Services/PayrollRules.php';
require_once __DIR__ . '/../app/Modules/Payroll/Services/PayCalculator.php';
require_once __DIR__ . '/../app/Modules/Payroll/Services/PayHours.php';
require_once __DIR__ . '/../app/Modules/Photos/Services/PhotoPositionService.php';
require_once __DIR__ . '/../app/Modules/Photos/Services/PhotoRefileService.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/PruningPlanService.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/PlantWorkService.php';
require_once __DIR__ . '/../app/Modules/Plants/Services/PlantLineInfoService.php';

// Live code brought back into git 2026-11-09 (security audit fix 3 B1)
require_once __DIR__ . '/../app/Modules/Accounting/Services/EtransferNudgeService.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/LookbackRules.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/LookbackService.php';
require_once __DIR__ . '/../app/Modules/CMS/Services/CmsFormSubmitRules.php';
require_once __DIR__ . '/../app/Modules/Invoices/Services/InvoiceService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/EmbedLeadRules.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/EmbedLeadService.php';
require_once __DIR__ . '/../app/Modules/Sales/Services/PipelineStageService.php';

// Live code brought back into git 2026-11-09 (security audit fix 3 B2: Mac-only branches)
require_once __DIR__ . '/../app/Core/IdempotencyGuard.php';
require_once __DIR__ . '/../app/Services/Net/SafeHttpFetcher.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaLlmGateway.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaAutonomyPolicy.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaMemoryService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaActionService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaWebsiteService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/Site/RobotsParser.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/Site/SiteCrawler.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/Site/SiteAuditRules.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaOpportunityScorer.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaRecommendationWriter.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaScheduledJobs.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/Site/WebsiteConnector.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/Site/CmsConnector.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaPublishService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaTokenVault.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaApiHandler.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaQueueBrief.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaServiceKey.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaFunnelRules.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaFeeds.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaEventService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaStoryWriter.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaStoryPublisher.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaBundleService.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaHeartFlow.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaPageMarkup.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaPageExtras.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaPageWriter.php';
require_once __DIR__ . '/../app/Modules/Marketing/Services/MiaPagePublisher.php';
require_once __DIR__ . '/../app/Modules/Accounting/Services/MonthDrilldownService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/PennyFocusService.php';
require_once __DIR__ . '/../app/Modules/Expenses/Services/ReceiptDocumentLinkService.php';
require_once __DIR__ . '/../app/Services/LlmUsageLog.php';
require_once __DIR__ . '/../app/Services/Receipts/ReceiptProfile.php';
require_once __DIR__ . '/../app/Services/BusinessIdentity.php';
require_once __DIR__ . '/../app/Services/PortalBrand.php';

// Give a visit to another company (2026-11-10)
require_once __DIR__ . '/../app/Modules/Subcontract/Services/SubcontractService.php';

// Automatic database updater (2026-11-09)
require_once __DIR__ . '/../app/Modules/Database/Services/SchemaUpdater.php';

// Public Ittai calculator tools (platform database only).
require_once __DIR__ . '/../app/Modules/Tools/Services/ToolCalculator.php';
require_once __DIR__ . '/../app/Modules/Tools/Services/SavedNumbersService.php';
require_once __DIR__ . '/../app/Modules/Tools/Services/ToolUsageCounter.php';
require_once __DIR__ . '/../app/Modules/Tools/Services/ToolResultMailer.php';
require_once __DIR__ . '/../app/Modules/Tools/Services/ToolThrottle.php';
