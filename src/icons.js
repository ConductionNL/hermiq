// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Icon registry for hermiq (ADR-077 semantic icon vocabulary).
//
// CnAppNav, CnIcon, CnIndexPage / CnDetailPage headers and empty states resolve
// an `icon` by PascalCase name through the registry that `registerIcons()`
// populates. A name that is not registered renders NO icon in the navigation —
// not a fallback glyph — so this file must cover every `icon` the manifests and
// register files name. Keep it in sync when you add a menu entry.
//
// Generated from the app's own manifests; every name is verified to exist in
// vue-material-design-icons.

import AccountDetailsOutline from 'vue-material-design-icons/AccountDetailsOutline.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AccountGroupOutline from 'vue-material-design-icons/AccountGroupOutline.vue'
import AlertOctagonOutline from 'vue-material-design-icons/AlertOctagonOutline.vue'
import BookOpenVariantOutline from 'vue-material-design-icons/BookOpenVariantOutline.vue'
import Bookshelf from 'vue-material-design-icons/Bookshelf.vue'
import Brain from 'vue-material-design-icons/Brain.vue'
import Cached from 'vue-material-design-icons/Cached.vue'
import CalculatorVariantOutline from 'vue-material-design-icons/CalculatorVariantOutline.vue'
import Calendar from 'vue-material-design-icons/Calendar.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import CallSplit from 'vue-material-design-icons/CallSplit.vue'
import CashMultiple from 'vue-material-design-icons/CashMultiple.vue'
import ChartBar from 'vue-material-design-icons/ChartBar.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import ChartLine from 'vue-material-design-icons/ChartLine.vue'
import ChartTimelineVariant from 'vue-material-design-icons/ChartTimelineVariant.vue'
import ChatOutline from 'vue-material-design-icons/ChatOutline.vue'
import Check from 'vue-material-design-icons/Check.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CheckDecagramOutline from 'vue-material-design-icons/CheckDecagramOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import Compare from 'vue-material-design-icons/Compare.vue'
import CompassOutline from 'vue-material-design-icons/CompassOutline.vue'
import Connection from 'vue-material-design-icons/Connection.vue'
import Creation from 'vue-material-design-icons/Creation.vue'
import DatabaseOutline from 'vue-material-design-icons/DatabaseOutline.vue'
import DeleteSweepOutline from 'vue-material-design-icons/DeleteSweepOutline.vue'
import Eye from 'vue-material-design-icons/Eye.vue'
import FileDocumentEditOutline from 'vue-material-design-icons/FileDocumentEditOutline.vue'
import FileDocumentMultipleOutline from 'vue-material-design-icons/FileDocumentMultipleOutline.vue'
import FileSign from 'vue-material-design-icons/FileSign.vue'
import FlagCheckered from 'vue-material-design-icons/FlagCheckered.vue'
import FlaskOutline from 'vue-material-design-icons/FlaskOutline.vue'
import ForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import Gauge from 'vue-material-design-icons/Gauge.vue'
import GraphOutline from 'vue-material-design-icons/GraphOutline.vue'
import History from 'vue-material-design-icons/History.vue'
import KeyOutline from 'vue-material-design-icons/KeyOutline.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import MapMarkerPath from 'vue-material-design-icons/MapMarkerPath.vue'
import MessageOutline from 'vue-material-design-icons/MessageOutline.vue'
import MessageTextOutline from 'vue-material-design-icons/MessageTextOutline.vue'
import MonitorScreenshot from 'vue-material-design-icons/MonitorScreenshot.vue'
import OfficeBuilding from 'vue-material-design-icons/OfficeBuilding.vue'
import Package from 'vue-material-design-icons/Package.vue'
import PackageVariant from 'vue-material-design-icons/PackageVariant.vue'
import PackageVariantClosed from 'vue-material-design-icons/PackageVariantClosed.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import PlayCircleOutline from 'vue-material-design-icons/PlayCircleOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Power from 'vue-material-design-icons/Power.vue'
import PuzzleOutline from 'vue-material-design-icons/PuzzleOutline.vue'
import RobotOutline from 'vue-material-design-icons/RobotOutline.vue'
import RocketLaunch from 'vue-material-design-icons/RocketLaunch.vue'
import ScaleBalance from 'vue-material-design-icons/ScaleBalance.vue'
import School from 'vue-material-design-icons/School.vue'
import SchoolOutline from 'vue-material-design-icons/SchoolOutline.vue'
import ShieldAlertOutline from 'vue-material-design-icons/ShieldAlertOutline.vue'
import ShieldCheckOutline from 'vue-material-design-icons/ShieldCheckOutline.vue'
import ShieldOutline from 'vue-material-design-icons/ShieldOutline.vue'
import Sitemap from 'vue-material-design-icons/Sitemap.vue'
import SourceBranch from 'vue-material-design-icons/SourceBranch.vue'
import StopCircleOutline from 'vue-material-design-icons/StopCircleOutline.vue'
import StoreOutline from 'vue-material-design-icons/StoreOutline.vue'
import TextBoxOutline from 'vue-material-design-icons/TextBoxOutline.vue'
import ThumbUpOutline from 'vue-material-design-icons/ThumbUpOutline.vue'
import Timeline from 'vue-material-design-icons/Timeline.vue'
import TimerSandComplete from 'vue-material-design-icons/TimerSandComplete.vue'
import ToolboxOutline from 'vue-material-design-icons/ToolboxOutline.vue'
import TrayArrowDown from 'vue-material-design-icons/TrayArrowDown.vue'
import Tune from 'vue-material-design-icons/Tune.vue'
import VectorLine from 'vue-material-design-icons/VectorLine.vue'
import ViewDashboard from 'vue-material-design-icons/ViewDashboard.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import Webhook from 'vue-material-design-icons/Webhook.vue'

export default {
	AccountDetailsOutline,
	AccountGroup,
	AccountGroupOutline,
	AlertOctagonOutline,
	BookOpenVariantOutline,
	Bookshelf,
	Brain,
	Cached,
	Compare,
	CalculatorVariantOutline,
	Calendar,
	CallSplit,
	CashMultiple,
	ChartBar,
	ChartBoxOutline,
	ChartLine,
	ChartTimelineVariant,
	ChatOutline,
	Check,
	CheckCircleOutline,
	CheckDecagramOutline,
	ClipboardCheckOutline,
	ClockOutline,
	Cog,
	CogOutline,
	CommentOutline,
	CompassOutline,
	Creation,
	Connection,
	DatabaseOutline,
	DeleteSweepOutline,
	Eye,
	FileDocumentEditOutline,
	FileSign,
	FlagCheckered,
	FlaskOutline,
	ForumOutline,
	Gauge,
	GraphOutline,
	CalendarClock,
	History,
	KeyOutline,
	LinkVariant,
	MapMarkerPath,
	MessageOutline,
	MessageTextOutline,
	MonitorScreenshot,
	OfficeBuilding,
	Package,
	PackageVariant,
	PackageVariantClosed,
	PlayCircleOutline,
	Pencil,
	Plus,
	PuzzleOutline,
	// No manifest names RobotOutline any more — agents carry the AI sparkles
	// (Creation) now. It stays REGISTERED because an agent's icon is free-form
	// (see AgentFormModal): an agent an operator already saved as RobotOutline
	// must keep rendering, and an unregistered name renders nothing at all
	// rather than a fallback glyph.
	Power,
	RobotOutline,
	RocketLaunch,
	ScaleBalance,
	School,
	SchoolOutline,
	FileDocumentMultipleOutline,
	ShieldAlertOutline,
	ShieldCheckOutline,
	ShieldOutline,
	Sitemap,
	SourceBranch,
	StopCircleOutline,
	StoreOutline,
	ThumbUpOutline,
	TextBoxOutline,
	Timeline,
	TimerSandComplete,
	ToolboxOutline,
	TrayArrowDown,
	Tune,
	VectorLine,
	ViewDashboard,
	ViewDashboardOutline,
	Webhook,
}
