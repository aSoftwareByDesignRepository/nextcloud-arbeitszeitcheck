// ATLAS_SHELL_BOTTOM_GAP_CONTRACT: shell bottom padding must survive
// overflowing content (shell_wrapper_shrink_bottom_gap).
import { test } from '@playwright/test';
import helper from '../../../_shared/e2e/atlas-bottom-gap-contract.js';

const { atlasShellBottomGapBody, atlasFormLogin } = helper;

test('ATLAS_SHELL_BOTTOM_GAP_CONTRACT', atlasShellBottomGapBody({
	test,
	appId: 'arbeitszeitcheck',
	basePath: '/index.php/apps/arbeitszeitcheck',
	main: '#azc-main-content',
	login: (page) => atlasFormLogin(page),
}));
