/**
 * Error handling for the Dropzone upload pages (see app.js).
 */

// 4xx responses that can succeed when the same chunk is sent again
const RETRYABLE_CLIENT_ERRORS = [408, 425, 429];

/**
 * Whether the server refused the upload for good (file type not allowed, too
 * large, not logged in...), so sending the same chunk again can't help.
 */
export function isPermanentRejection(status) {
    return (
        status >= 400 && status < 500 && !RETRYABLE_CLIENT_ERRORS.includes(status)
    );
}

/**
 * Dropzone retries a failed chunk whatever the status code, and has no option
 * to change that. Fail straight away when the server rejected the file.
 */
export function skipRetriesForRejectedFiles(dropzone) {
    const handleUploadError = dropzone._handleUploadError;

    dropzone._handleUploadError = function (files, xhr, response) {
        if (files[0].status !== "canceled" && isPermanentRejection(xhr.status)) {
            this._errorProcessing(
                files,
                response || `Server responded with ${xhr.status} code.`,
                xhr
            );
            return;
        }

        handleUploadError.call(this, files, xhr, response);
    };
}

/**
 * Add a failed file and the reason to the error area. Uses textContent because
 * file names and server messages must not be parsed as HTML.
 */
export function showUploadError(container, fileName, message) {
    const reason =
        message && typeof message === "object"
            ? message.error || message.message || "Unknown error"
            : message;

    const line = document.createElement("p");
    line.className = "text-red-500";
    line.textContent = `Error uploading ${fileName}: ${reason}`;

    container.appendChild(line);
    container.classList.remove("hidden");
}

export function clearUploadErrors(container) {
    container.replaceChildren();
    container.classList.add("hidden");
}
