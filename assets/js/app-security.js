/**
 * Hai hàm dùng chung cho mọi trang:
 *  - postForm(url, data): gửi AJAX dạng POST, tự kèm CSRF token
 *  - <a data-method="post">: link nhưng gửi bằng POST kèm CSRF token (nút Xóa, Duyệt, Hủy đơn...)
 */
(function () {
    'use strict';

    const meta = document.querySelector('meta[name="csrf-token"]');
    const csrf = { name: meta.dataset.name, value: meta.content };

    window.postForm = function (url, data) {
        const body = data instanceof FormData ? data : new FormData();
        if (data && !(data instanceof FormData)) {
            Object.keys(data).forEach(function (key) { body.append(key, data[key]); });
        }
        body.set(csrf.name, csrf.value);
        return fetch(url, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        });
    };

    document.addEventListener('click', function (event) {
        const link = event.target.closest('a[data-method="post"]');
        // Bấm Hủy trong hộp confirm() thì sự kiện đã bị chặn, không gửi gì
        if (!link || event.defaultPrevented) return;
        event.preventDefault();

        const form = document.createElement('form');
        form.method = 'POST';
        form.action = link.href;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = csrf.name;
        input.value = csrf.value;
        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
    });
})();
