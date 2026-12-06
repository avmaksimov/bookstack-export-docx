-- Trusted, module-owned filter. Never read arbitrary paths from document HTML.
-- PHP creates a private per-request cwd and writes only validated raster files.
local mime = {
    png = "image/png",
    jpeg = "image/jpeg",
    gif = "image/gif",
    webp = "image/webp"
}
local loaded = {}

function Image(img)
    local hash, ext = img.src:match("^media/([0-9a-f]+)%.([a-z]+)$")
    if not hash or #hash ~= 64 or not mime[ext] then
        error("Unexpected export image reference")
    end
    if not loaded[img.src] then
        local file = assert(io.open(img.src, "rb"), "Cannot open export image")
        local size = file:seek("end")
        if not size or size == 0 or size > 12 * 1024 * 1024 then
            file:close()
            error("Invalid export image size")
        end
        assert(file:seek("set", 0))
        local data = file:read(size)
        file:close()
        if not data or #data ~= size then
            error("Cannot read export image")
        end
        pandoc.mediabag.insert(img.src, mime[ext], data)
        loaded[img.src] = true
    end
    return img
end
