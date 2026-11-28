<dialog id="rentalPostConfirmation" class="rp-confirm-dialog" aria-labelledby="rentalPostConfirmationTitle">
    <form>
        <h2 id="rentalPostConfirmationTitle" class="h5 mb-2"></h2>
        <p class="text-secondary mb-3" data-confirm-post></p>

        <div data-confirm-reason hidden>
            <label for="rentalPostReason" class="form-label">Lý do gửi cho chủ trọ</label>
            <textarea id="rentalPostReason" class="form-control" rows="4" maxlength="500"></textarea>
        </div>

        <div class="rp-moderation-buttons justify-content-end mt-3">
            <button type="button" class="rp-btn rp-btn-light" data-confirm-cancel>Hủy</button>
            <button type="submit" class="rp-btn rp-btn-primary">Xác nhận</button>
        </div>
    </form>
</dialog>
