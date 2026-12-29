(() => {
    'use strict';
    const more = document.getElementById('dm-more');
    const sheet = document.getElementById('dm-sheet');
    if (!more || !sheet || !sheet.showModal || more.dataset.ready) return;
    const nav = more.closest('.dm-nav');
    if (!nav) return;
    more.dataset.ready = 'true';
    const compact = matchMedia('screen and (max-width: 850px), screen and (max-height: 480px)');
    const list = document.getElementById('dm-sheet-links');
    const counter = document.getElementById('dm-more-count');
    const keys = more.dataset.keys.split(',');
    const links = Array.from(nav.querySelectorAll(':scope > a'));
    if (links.length <= 5) return;

    // Keep routine actions in the same positions when a different page is opened.
    const priorities = {
        officer: ['dashboard','officer.reviews.*','routing.map','cm-link'],
        civilian: ['dashboard','reports.create','routing.map','alerts.*'],
        admin: ['dashboard','routing.teams','dashboard.staff','an-link']
    };
    const wanted = priorities[more.dataset.role] || [];
    const lookup = new Map(links.map((link,i)=>[link.id || keys[i],link]));
    const pinned = [...new Set([...wanted.map(k=>lookup.get(k)).filter(Boolean),...links])].slice(0,4);
    const overflow = links.filter(link=>!pinned.includes(link));
    // Restore the exact desktop DOM, including the position of the CSS and script tags.
    const slots = links.map(link=>{
        const slot = document.createComment('nav');
        link.before(slot);
        return slot;
    });
    const messages = nav.querySelector('#cm-link');
    const badge = messages?.querySelector('b');
    const current = overflow.find(a=>a.hasAttribute('aria-current'));
    const currentLabel = current?.querySelector('.dm-full')?.textContent.trim();
    more.classList.toggle('dm-here',Boolean(current));

    function syncBadge() {
        const text = badge && list.contains(messages) && !badge.hidden ? badge.textContent.trim() : '';
        counter.hidden = !text;
        counter.textContent = text;
        more.setAttribute('aria-label','More'+(currentLabel ? ', current page '+currentLabel : '')+
            (text ? ', '+text+' unread announcements' : ''));
    }
    if (badge && overflow.includes(messages)) {
        new MutationObserver(syncBadge).observe(badge,{
            attributes:true,attributeFilter:['hidden'],childList:true,subtree:true,characterData:true
        });
    }
    function arrange() {
        const focused = document.activeElement;
        if (sheet.open) sheet.close();
        if (compact.matches) {
            more.before(...pinned);
            list.replaceChildren(...overflow);
            more.hidden = false;
            nav.classList.add('dm-compact');
            if (overflow.includes(focused)) more.focus({preventScroll:true});
        } else {
            links.forEach((link,i)=>slots[i].after(link));
            nav.classList.remove('dm-compact');
            more.hidden = true;
            if (focused===more || focused===close) {
                (current || pinned[0]).focus({preventScroll:true});
            }
        }
        if (links.includes(focused) && !list.contains(focused)) focused.focus({preventScroll:true});
        syncBadge();
    }
    const close = document.getElementById('dm-sheet-close');
    more.addEventListener('click',()=>{
        if (!compact.matches || sheet.open) return;
        const account = document.getElementById('dm-user');
        if (account) account.open = false;
        sheet.showModal();
        more.setAttribute('aria-expanded','true');
        sheet.scrollTop = 0;
        if (current) current.scrollIntoView({block:'nearest'});
    });
    close.addEventListener('click',()=>sheet.close());
    sheet.addEventListener('click',event=>{
        if (event.target!==sheet) return;
        const rect=sheet.getBoundingClientRect();
        if (event.clientX<rect.left || event.clientX>rect.right ||
            event.clientY<rect.top || event.clientY>rect.bottom) sheet.close();
    });
    sheet.addEventListener('close',()=>{
        if (sheet.open) return;
        more.setAttribute('aria-expanded','false');
        if (!more.hidden) more.focus({preventScroll:true});
    });
    list.addEventListener('click',event=>{
        if (event.target.closest('a')) sheet.close();
    });
    window.addEventListener('pagehide',()=>{if (sheet.open) sheet.close();});
    compact.addEventListener('change',arrange);
    arrange();
})();
