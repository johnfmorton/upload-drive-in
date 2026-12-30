import Dropzone from "dropzone";
import {
    clearUploadErrors,
    isPermanentRejection,
    showUploadError,
    skipRetriesForRejectedFiles,
} from "../../resources/js/upload-errors";

describe("isPermanentRejection", () => {
    test.each([400, 401, 403, 413, 419, 422])("%i is permanent", (status) => {
        expect(isPermanentRejection(status)).toBe(true);
    });

    test.each([0, 408, 425, 429, 500, 502, 503])("%i can be retried", (status) => {
        expect(isPermanentRejection(status)).toBe(false);
    });
});

// Uses the real Dropzone, because the fix wraps one of its internal methods
describe("skipRetriesForRejectedFiles", () => {
    let dropzone, file, onError;

    beforeEach(() => {
        onError = jest.fn();
        dropzone = new Dropzone(document.createElement("div"), {
            url: "/upload",
            chunking: true,
            retryChunks: true,
            retryChunksLimit: 3,
            error: onError,
            complete: () => {},
        });
        dropzone._uploadData = jest.fn();
        skipRetriesForRejectedFiles(dropzone);
        file = { status: "uploading", upload: { chunked: true, chunks: [], totalChunkCount: 1 } };
    });

    const respond = (status, response) => {
        const xhr = { status };
        file.upload.chunks[0] = { xhr, retries: 0, dataBlock: {} };
        dropzone._handleUploadError([file], xhr, response);
    };

    test("fails at once with the server's reason when the file is rejected", () => {
        const response = { error: "File type is not allowed: Windows program" };
        respond(422, response);

        expect(dropzone._uploadData).not.toHaveBeenCalled();
        expect(onError).toHaveBeenCalledTimes(1);
        expect(onError.mock.calls[0][1]).toBe(response);
        expect(file.status).toBe("error");
    });

    test("still retries server errors", () => {
        respond(500);

        expect(dropzone._uploadData).toHaveBeenCalledTimes(1);
        expect(onError).not.toHaveBeenCalled();
    });

    test("ignores canceled files", () => {
        file.status = "canceled";
        respond(422);

        expect(onError).not.toHaveBeenCalled();
    });
});

describe("error area", () => {
    let container;

    beforeEach(() => {
        container = document.createElement("div");
        container.className = "hidden";
    });

    test("shows the server's reason", () => {
        showUploadError(container, "setup.exe", { error: "Not allowed" });

        expect(container.textContent).toBe("Error uploading setup.exe: Not allowed");
        expect(container.classList.contains("hidden")).toBe(false);
    });

    test("does not parse file names as HTML", () => {
        showUploadError(container, "<img src=x onerror=alert(1)>.pdf", "Nope");

        expect(container.querySelector("img")).toBeNull();
    });

    test("clears old errors", () => {
        showUploadError(container, "a.exe", "Nope");
        clearUploadErrors(container);

        expect(container.childElementCount).toBe(0);
        expect(container.classList.contains("hidden")).toBe(true);
    });
});
