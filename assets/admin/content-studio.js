(() => {
	'use strict';
	const root = document.querySelector('[data-wsaisa-content]');
	if (!root || !window.WSAISAAI) return;

	const api = window.WSAISAAI;
	const prompt = root.querySelector('#wsaisa-content-prompt');
	const planButton = root.querySelector('#wsaisa-content-plan');
	const status = root.querySelector('#wsaisa-content-status');
	const compose = root.querySelector('[data-content-compose]');
	const preview = root.querySelector('[data-content-preview]');
	const result = root.querySelector('[data-content-result]');
	const empty = root.querySelector('[data-content-empty]');
	const recent = root.querySelector('[data-content-recent]');
	const recentList = root.querySelector('[data-content-recent-list]');
	const restartButton = root.querySelector('[data-content-restart]');
	const approveButton = root.querySelector('[data-content-approve]');
	const reviewStatus = root.querySelector('[data-content-review-status]');
	const metaBlock = root.querySelector('[data-content-meta-block]');
	if (!prompt || !planButton || !status || !compose || !preview || !result || !restartButton || !approveButton || !reviewStatus || !metaBlock) return;

	let actionId = '';
	let latestPreview = {};
	let hasDrafts = root.dataset.contentHasDrafts === 'true';
	let isHalted = false;
	const defaultPlanLabel = planButton.textContent.trim();

	const message = (key, fallback) => (api.i18n && api.i18n[key]) || fallback;
	const setStatus = (value) => { status.textContent = value || ''; };
	// The compose card is hidden during the review, so the review has a status line of its own.
	const setReviewStatus = (value) => { reviewStatus.textContent = value || ''; };
	const setEmptyVisible = (visible) => {
		if (empty) empty.hidden = !visible;
	};
	const setPlanButton = (busy) => {
		planButton.textContent = busy ? message('contentWriting', 'Writing...') : defaultPlanLabel;
	};
	const haltComposer = () => {
		isHalted = true;
		prompt.disabled = true;
		planButton.disabled = true;
	};
	const request = async (path, data) => {
		const response = await fetch(api.restUrl + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': api.nonce },
			body: JSON.stringify(data)
		}).catch(() => { throw new Error(message('networkError', 'Network error. Please try again.')); });
		const payload = window.WSAISAShell.session(await response.json().catch(() => ({})));
		if (!response.ok || !payload.ok) {
			const reasons = [payload.message].concat(payload.errors || []).filter(Boolean).join(' ');
			const error = new Error(reasons || message('networkError', 'Network error. Please try again.'));
			error.code = payload.code || '';
			error.status = response.status;
			throw error;
		}
		return payload;
	};
	const write = (selector, value) => {
		const node = root.querySelector(selector);
		if (node) node.textContent = value || '-';
	};
	const appendRecentDraft = (draft) => {
		if (!recent || !recentList) return;

		const row = document.createElement('div');
		row.className = 'sp-content-recent__row';
		row.dataset.contentRecentRow = '';
		const main = document.createElement('div');
		main.className = 'sp-content-recent__main';
		const title = document.createElement('div');
		title.className = 'sp-content-recent__title';
		title.dir = 'auto';
		title.textContent = draft.title || message('contentUntitledDraft', 'Untitled draft');
		const meta = document.createElement('div');
		meta.className = 'sp-content-recent__meta';
		meta.textContent = `${draft.post_type === 'page' ? message('contentPage', 'Page') : message('contentPost', 'Post')} · ${message('contentJustNow', 'Just now')}`;
		const state = document.createElement('span');
		state.className = 'sp-content-recent__state sp-content-recent__state--warn';
		state.textContent = message('contentDraftSaved', 'Draft saved');
		main.append(title, meta);
		row.append(main, state);
		recentList.prepend(row);
		recent.hidden = false;
	};

	planButton.addEventListener('click', async () => {
		const brief = prompt.value.trim();
		if (!brief) {
			setStatus(message('contentBriefRequired', 'Describe the draft first.'));
			prompt.focus();
			return;
		}
		planButton.disabled = true;
		setPlanButton(true);
		setStatus(message('contentPlanning', 'Building a reviewable draft...'));
		try {
			// A draft started from an unanswered question carries its reference; the server links the draft after approval.
			const sourceGap = compose.dataset.contentSourceGap || '';
			const payload = await request('content/plan', sourceGap ? { prompt: brief, source_gap: sourceGap } : { prompt: brief });
			actionId = payload.action_id || '';
			if (!actionId) throw new Error(message('networkError', 'Network error. Please try again.'));
			latestPreview = payload.preview || {};
			write('[data-content-type]', latestPreview.post_type === 'page' ? message('contentPage', 'Page') : message('contentPost', 'Post'));
			write('[data-content-title]', latestPreview.title);
			write('[data-content-slug]', latestPreview.slug);
			write('[data-content-excerpt]', latestPreview.excerpt);
			write('[data-content-meta]', latestPreview.meta_description);
			metaBlock.querySelector('[data-content-meta-note]').hidden = !latestPreview.meta_description;
			write('[data-content-body]', latestPreview.body);
			root.querySelector('[data-content-body]').dir = window.WSAISAShell.direction(latestPreview.body);
			write('[data-content-risk]', message(`contentRisk_${latestPreview.risk_level}`, latestPreview.risk_level));
			write('[data-content-notes]', latestPreview.notes);
			compose.hidden = true;
			setEmptyVisible(false);
			preview.hidden = false;
			result.hidden = true;
			approveButton.disabled = false;
			setReviewStatus('');
			setStatus('');
		} catch (error) {
			setStatus(error.message);
			if (error.code === 'usage_cap_reached' || error.code === 'integration_disabled') haltComposer();
		} finally {
			if (!isHalted) {
				planButton.disabled = false;
				setPlanButton(false);
			}
		}
	});

	restartButton.addEventListener('click', () => {
		actionId = '';
		latestPreview = {};
		preview.hidden = true;
		result.hidden = true;
		compose.hidden = false;
		setEmptyVisible(!hasDrafts);
		setStatus('');
		prompt.focus();
	});

	approveButton.addEventListener('click', async (event) => {
		if (!actionId) return;
		const button = event.currentTarget;
		button.disabled = true;
		// Leaving the review now would let this result replace the next brief.
		restartButton.disabled = true;
		setReviewStatus(message('contentCreating', 'Creating your WordPress draft...'));
		try {
			const payload = await request('content/execute', { action_id: actionId });
			const data = payload.result || {};
			result.textContent = '';
			const text = document.createElement('p');
			text.textContent = message('contentCreated', 'Draft created. Review and publish it from WordPress when you are ready.');
			result.appendChild(text);
			if (data.edit_url) {
				const link = document.createElement('a');
				link.className = 'sp-btn sp-btn--ghost sp-btn--sm';
				link.href = data.edit_url;
				link.textContent = message('contentOpenDraft', 'Open draft in WordPress');
				result.appendChild(link);
			}
			if (latestPreview.meta_description) result.appendChild(metaBlock.cloneNode(true));
			appendRecentDraft(latestPreview);
			hasDrafts = true;
			root.dataset.contentHasDrafts = 'true';
			setEmptyVisible(false);
			actionId = '';
			preview.hidden = true;
			result.hidden = false;
			setReviewStatus('');
		} catch (error) {
			setReviewStatus(error.message);
			// 422 is the server's final word on this proposal: it expired or its one approval is used up.
			if (error.status === 422) actionId = '';
		} finally {
			button.disabled = !actionId;
			restartButton.disabled = false;
		}
	});
})();
