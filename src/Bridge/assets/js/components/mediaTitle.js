// Offers to give a title to a freshly uploaded media, below its preview. The
// title is saved when the field changes, or on Enter: the uploader may live in
// a modal inside another form, so Enter must never submit that form, and the
// field is not wrapped in a form of its own (forms cannot be nested).
const offerTitle = (previewElement, fileInfo) => {
  const container = previewElement?.querySelector('[data-upload-title]');

  if (!container || !fileInfo?.titleUrl || !fileInfo?.titleToken || !fileInfo?.mediaUrl) {
    return;
  }

  const input = container.querySelector('[data-upload-title-input]');
  const state = container.querySelector('[data-upload-title-state]');
  let savedTitle = '';
  let pending = null;

  if (!input) {
    return;
  }

  const setState = (name) => {
    container.setAttribute('data-state', name);

    if (state) {
      state.textContent = state.getAttribute(`data-${name}-label`) ?? '';
    }
  };

  const save = () => {
    const title = input.value.trim();

    if (title === savedTitle || pending) {
      return;
    }

    const body = new FormData();
    body.append('metadata_title[key]', fileInfo.mediaUrl);
    body.append('metadata_title[title]', title);
    body.append('metadata_title[_token]', fileInfo.titleToken);

    setState('saving');
    pending = fetch(fileInfo.titleUrl, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }

        return response.json();
      })
      .then((data) => {
        savedTitle = data.title ?? '';

        // the server value (trimmed) replaces the field only if nothing was typed since
        if (input.value.trim() === title) {
          input.value = savedTitle;
        }

        setState('saved');
        document.dispatchEvent(new CustomEvent('media-titled', { detail: { path: fileInfo.mediaUrl, title: data.title ?? null } }));
      })
      .catch(() => setState('error'))
      .finally(() => {
        pending = null;

        // typed while the previous title was being saved
        if ('error' !== container.getAttribute('data-state') && input.value.trim() !== savedTitle) {
          save();
        }
      });
  };

  input.addEventListener('keydown', (event) => {
    // Enter also validates an IME composition (accents, CJK...): only a plain Enter saves
    if ('Enter' === event.key && !event.isComposing) {
      event.preventDefault();
      event.stopPropagation();
      save();
    }
  });
  input.addEventListener('change', () => save());
  // a click in the field must not reach the preview, which may pick the media
  input.addEventListener('click', (event) => event.stopPropagation());

  container.hidden = false;
};

export default offerTitle;
