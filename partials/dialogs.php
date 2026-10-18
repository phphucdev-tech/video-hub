<dialog class="sheet" id="confirmDialog" aria-labelledby="confirmTitle">
  <form method="dialog">
    <div class="sheet-head"><h2 id="confirmTitle"></h2></div>
    <div class="sheet-body"><p id="confirmMessage"></p></div>
    <div class="sheet-foot">
      <button type="submit" class="btn btn--quiet" value="cancel">Hủy</button>
      <button type="submit" class="btn btn--danger" value="ok" id="confirmOk"></button>
    </div>
  </form>
</dialog>

<dialog class="sheet" id="conflictDialog" aria-labelledby="conflictTitle">
  <form method="dialog">
    <div class="sheet-head"><h2 id="conflictTitle">File này đã có trên máy</h2></div>
    <div class="sheet-body"><p id="conflictName"></p></div>
    <div class="sheet-foot">
      <button type="submit" class="btn btn--quiet" value="skip">Bỏ qua</button>
      <button type="submit" class="btn" value="keepboth">Giữ cả hai</button>
      <button type="submit" class="btn btn--accent" value="overwrite">Ghi đè</button>
    </div>
  </form>
</dialog>

<dialog class="sheet" id="renameDialog" aria-labelledby="renameTitle">
  <form method="dialog" id="renameForm" novalidate>
    <div class="sheet-head"><h2 id="renameTitle">Đổi tên hiển thị</h2></div>
    <div class="sheet-body">
      <label class="field-label" for="renameInput">Tên mới</label>
      <input class="field" id="renameInput" maxlength="200" autocomplete="off" enterkeyhint="done">
      <p class="field-hint" id="renameHint">Chỉ đổi tên hiển thị, file gốc trên máy giữ nguyên. Để trống để dùng lại tên file.</p>
    </div>
    <div class="sheet-foot">
      <button type="submit" class="btn btn--quiet" value="cancel" formnovalidate>Hủy</button>
      <button type="submit" class="btn btn--accent" value="save">Lưu tên</button>
    </div>
  </form>
</dialog>
