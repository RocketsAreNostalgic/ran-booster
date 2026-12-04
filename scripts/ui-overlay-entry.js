import './ui-runtime-entry.js';
import { AlertDialog, Dialog, Input, Popover, Tabs } from '@wordpress/ui';

Object.assign(window.ranBoosterUI, {
	AlertDialog: {
		Root: AlertDialog.Root,
		Popup: AlertDialog.Popup,
		Portal: AlertDialog.Portal,
	},
	Dialog: {
		Root: Dialog.Root,
		Popup: Dialog.Popup,
		Header: Dialog.Header,
		Title: Dialog.Title,
		Description: Dialog.Description,
		Content: Dialog.Content,
		Footer: Dialog.Footer,
		CloseIconButton: Dialog.CloseIconButton,
		Portal: Dialog.Portal,
	},
	Input,
	Popover: {
		Root: Popover.Root,
		Trigger: Popover.Trigger,
		Popup: Popover.Popup,
		Title: Popover.Title,
		Close: Popover.Close,
	},
	Tabs: {
		Root: Tabs.Root,
		List: Tabs.List,
		Tab: Tabs.Tab,
		Panel: Tabs.Panel,
	},
});
