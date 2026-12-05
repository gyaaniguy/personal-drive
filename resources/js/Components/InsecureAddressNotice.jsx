// Shown instead of the app on an address the browser does not treat as secure
// (plain HTTP on anything but localhost): the drive cannot run there.
export default function InsecureAddressNotice() {
    return (
        <div className="flex items-center justify-center h-screen bg-gray-100 px-4">
            <div className="text-center max-w-xl">
                <h1 className="text-4xl font-bold text-red-600">
                    This address is not secure
                </h1>
                <p className="mt-4 text-lg text-gray-700">
                    Personal Drive only works over HTTPS, or on the computer it
                    runs on (localhost).
                </p>
            </div>
        </div>
    );
}
