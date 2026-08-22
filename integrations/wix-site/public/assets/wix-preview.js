(() => {
  const body = document.body;
  const feedUrl = body.dataset.feedUrl;
  const operationsOrigin = body.dataset.operationsOrigin;
  const menuButton = document.querySelector('.menu-toggle');
  const navigation = document.querySelector('#site-navigation');

  if (menuButton && navigation) {
    menuButton.addEventListener('click', () => {
      const isOpen = menuButton.getAttribute('aria-expanded') === 'true';
      menuButton.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
      navigation.classList.toggle('is-open', !isOpen);
    });
  }

  const formatDate = (value) => {
    if (typeof value !== 'string' || value.length === 0) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat('en-US', {
      month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit',
      timeZone: 'America/Chicago', timeZoneName: 'short',
    }).format(date);
  };

  const appendText = (parent, tag, text, className) => {
    if (typeof text !== 'string' || text.trim() === '') return null;
    const element = document.createElement(tag);
    if (className) element.className = className;
    element.textContent = text.trim();
    parent.append(element);
    return element;
  };

  const makeMeta = (record) => {
    const data = record.data || {};
    const values = [
      formatDate(data.startAt),
      typeof data.schedule === 'string' ? data.schedule : '',
      typeof data.location === 'string' ? data.location : '',
      typeof data.learningTrack === 'string' ? data.learningTrack : '',
      typeof data.ageRange === 'string' ? data.ageRange : '',
    ].filter(Boolean).slice(0, 3);
    if (values.length === 0) return null;
    const meta = document.createElement('div');
    meta.className = 'meta';
    values.forEach((value) => appendText(meta, 'span', value));
    return meta;
  };

  const actionFor = (kind, id) => {
    if (!operationsOrigin || !id) return null;
    if (kind === 'event' || kind === 'program') return { label: 'View registration', href: `${operationsOrigin}/register?offering=${encodeURIComponent(id)}` };
    if (kind === 'volunteer_shift') return { label: 'Offer seva', href: `${operationsOrigin}/volunteer?shift=${encodeURIComponent(id)}` };
    if (kind === 'fundraising_campaign') return { label: 'View campaign', href: `${operationsOrigin}/pledge?campaign=${encodeURIComponent(id)}` };
    return null;
  };

  const renderCard = (record) => {
    const data = record && typeof record.data === 'object' ? record.data : {};
    const article = document.createElement('article');
    article.className = 'dynamic-card';
    const kicker = record.kind === 'volunteer_shift' ? 'Seva opportunity' : record.kind === 'fundraising_campaign' ? 'Approved campaign' : 'Current program';
    appendText(article, 'span', kicker, 'card-kicker');
    appendText(article, 'h3', data.title || 'Temple update');
    const meta = makeMeta(record);
    if (meta) article.append(meta);
    appendText(article, 'p', data.summary || data.eventName || 'Details are available from the temple coordinator.');
    const action = actionFor(record.kind, record.id);
    if (action) {
      const link = document.createElement('a');
      link.href = action.href;
      link.textContent = `${action.label} →`;
      article.append(link);
    }
    return article;
  };

  const renderEmpty = (list, kind, failed = false) => {
    list.replaceChildren();
    const empty = document.createElement('article');
    empty.className = 'dynamic-empty';
    appendText(empty, 'span', failed ? 'Preview unavailable' : 'Nothing published yet', 'card-kicker');
    const heading = failed ? 'The live preview could not connect.' : kind === 'campaigns' ? 'No public campaign is active.' : kind === 'sevaOpportunities' ? 'No seva shift is open right now.' : 'No current program is published.';
    appendText(empty, 'h3', heading);
    appendText(empty, 'p', failed ? 'The public website remains safe and usable; reconnect Temple Operations to show approved live records.' : 'Nominated coordinators can publish an approved record when it is ready.');
    list.append(empty);
  };

  const updateStatuses = (message, isLive) => {
    document.querySelectorAll('[data-feed-status]').forEach((element) => {
      element.textContent = message;
      element.classList.toggle('is-live', isLive);
    });
  };

  const loadFeed = async () => {
    const lists = [...document.querySelectorAll('[data-feed-list]')];
    if (!feedUrl || lists.length === 0) return;
    try {
      const response = await fetch(feedUrl, { credentials: 'omit', headers: { Accept: 'application/json' } });
      if (!response.ok) throw new Error('feed unavailable');
      const payload = await response.json();
      lists.forEach((list) => {
        const key = list.dataset.feedList;
        const records = Array.isArray(payload[key]) ? payload[key].slice(0, 6) : [];
        if (records.length === 0) return renderEmpty(list, key);
        list.replaceChildren(...records.map(renderCard));
      });
      const generated = formatDate(payload.generatedAt);
      updateStatuses(generated ? `Live · updated ${generated}` : 'Live approved content', true);
    } catch {
      lists.forEach((list) => renderEmpty(list, list.dataset.feedList, true));
      updateStatuses('Preview feed unavailable', false);
    }
  };

  loadFeed();
})();
